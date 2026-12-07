<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Application;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Fiscal\Application\CurrencyScales;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Repository\UserRepository;
use App\Licensing\Domain\Exception\InvalidPayment;
use App\Licensing\Domain\Exception\PaymentAlreadyDeclared;
use App\Licensing\Domain\Exception\PaymentNotFound;
use App\Licensing\Domain\Exception\SubscriptionNotManaged;
use App\Licensing\Domain\Model\PaymentDeclaration;
use App\Licensing\Domain\Repository\PaymentDeclarationRepository;
use App\Licensing\Domain\Repository\SubscriptionRepository;
use App\Licensing\Domain\ValueObject\DeclarationStatus;
use App\Licensing\Domain\ValueObject\DeclaredPayment;
use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\MembershipRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Cash and transfers (docs/SPEC.md § 7, 2026-09-17): a company declares what it paid, the operator confirms or rejects
 * it, and only a confirmation carries the covered time forward. One declaration waits at a time, so a company cannot
 * keep itself open by declaring again and again; a declaration held the lock off for the hold days either way, and a
 * rejection ends that at once.
 *
 * The mails are queued with the declaration or the decision, so a mail server out of reach delays them and fails
 * nothing; the notification centre is told once the change is stored, never of one that rolled back.
 */
final readonly class ManagePayments implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'payment_declaration';
    public const string DECLARED = 'subscription.payment_declared';
    public const string CONFIRMED = 'subscription.payment_confirmed';
    public const string REJECTED = 'subscription.payment_rejected';
    /** What the operator and the company's owners see in their notification centre. */
    public const string NOTIFICATION_DECLARED = 'subscription.payment_declared';
    public const string NOTIFICATION_DECIDED = 'subscription.payment_decided';

    public function __construct(
        private PaymentDeclarationRepository $declarations,
        private SubscriptionRepository $subscriptions,
        private MembershipRepository $memberships,
        private UserRepository $users,
        private Notifications $notifications,
        private PaymentMails $mails,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private Transactions $transactions,
        private CurrencyScales $scales,
    ) {
    }

    /**
     * @throws SubscriptionNotManaged when licensing does not manage the company: there is nothing to pay for here
     * @throws PaymentAlreadyDeclared when one already waits for a decision
     * @throws InvalidPayment         when the payment itself cannot be true
     */
    public function declare(Company $company, DeclaredPayment $payment, Uuid $userId): PaymentDeclaration
    {
        if (null === $this->subscriptions->ofCompany($company->getId())) {
            throw new SubscriptionNotManaged('This company has no subscription to pay for.');
        }
        if (null !== $this->declarations->openOfCompany($company->getId())) {
            throw new PaymentAlreadyDeclared('A payment is already waiting for a decision.');
        }

        return $this->transactions->run(function () use ($company, $payment, $userId): PaymentDeclaration {
            $declaration = new PaymentDeclaration($company, $payment, $userId, $this->clock->now());
            $this->declarations->save($declaration);
            $this->record($declaration, self::DECLARED, $userId);
            foreach ($this->users->platformOperators() as $operator) {
                $this->mails->declared($declaration->getId(), $operator->getId());
            }
            $this->tellOperators($declaration);

            return $declaration;
        });
    }

    /**
     * @param int $periods how many billing periods the payment covers; ignored when it is rejected
     *
     * @throws PaymentNotFound
     * @throws InvalidPayment  when it was already decided
     */
    public function decide(Uuid $declarationId, bool $confirmed, Uuid $operatorId, ?string $note = null, int $periods = 1): PaymentDeclaration
    {
        return $this->transactions->run(function () use ($declarationId, $confirmed, $operatorId, $note, $periods): PaymentDeclaration {
            // Held and read afresh: a declaration decided since it was read is refused, never decided twice.
            $declaration = $this->declarations->lockedOfId($declarationId) ?? throw new PaymentNotFound('No such payment declaration.');
            $now = $this->clock->now();
            $confirmed ? $declaration->confirm($operatorId, $now, $note) : $declaration->reject($operatorId, $now, $note);
            $this->declarations->save($declaration);
            $this->record($declaration, $confirmed ? self::CONFIRMED : self::REJECTED, $operatorId);
            $paidThrough = $confirmed ? $this->coverPaidPeriods($declaration, $periods, $now) : null;
            foreach ($this->owners($declaration) as $owner) {
                $this->mails->decided($declaration->getId(), $owner->getId(), $paidThrough);
            }
            $this->tellOwners($declaration);

            return $declaration;
        });
    }

    /** The end of the covered time once carried forward, or null when the company has no subscription to extend. */
    private function coverPaidPeriods(PaymentDeclaration $declaration, int $periods, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        // A company whose subscription was stopped between the declaration and the decision has nothing to extend;
        // one revised since is carried forward as it is now.
        $subscription = $this->subscriptions->lockedOfCompany($declaration->getCompany()->getId());
        if (null === $subscription) {
            return null;
        }
        $subscription->coverPeriods($periods, $now);
        $this->subscriptions->save($subscription);

        return $subscription->getTerms()->paidUntil;
    }

    /** @return list<User> */
    private function owners(PaymentDeclaration $declaration): array
    {
        $owners = [];
        foreach ($this->memberships->ofCompany($declaration->getCompany()->getId()) as $membership) {
            if (Role::OWNER === $membership->getRole()->getName()) {
                $owners[] = $membership->getUser();
            }
        }

        return $owners;
    }

    private function tellOperators(PaymentDeclaration $declaration): void
    {
        $company = $declaration->getCompany();
        foreach ($this->users->platformOperators() as $operator) {
            $this->notifications->publish(new Notification(
                'user:'.$operator->getId()->toRfc4122(),
                self::NOTIFICATION_DECLARED,
                [
                    'company' => $company->getName(),
                    'amount' => $declaration->getAmount(),
                    'currency' => $declaration->getCurrency(),
                    'scale' => $this->scales->of($declaration->getCurrency()),
                    'declaration_id' => $declaration->getId()->toRfc4122(),
                ],
            ));
        }
    }

    private function tellOwners(PaymentDeclaration $declaration): void
    {
        $company = $declaration->getCompany();
        $confirmed = DeclarationStatus::Confirmed === $declaration->getStatus();
        foreach ($this->owners($declaration) as $owner) {
            $this->notifications->publish(new Notification(
                'user:'.$owner->getId()->toRfc4122(),
                self::NOTIFICATION_DECIDED,
                [
                    'company' => $company->getName(),
                    'confirmed' => $confirmed,
                    // Which answer, as a word the bell picks its sentence by: confirmed, or refused and another may be declared.
                    'decision' => $confirmed ? 'confirmed' : 'refused',
                    'amount' => $declaration->getAmount(),
                    'currency' => $declaration->getCurrency(),
                    'scale' => $this->scales->of($declaration->getCurrency()),
                ],
                $company->getId()->toRfc4122(),
            ));
        }
    }

    private function record(PaymentDeclaration $declaration, string $action, Uuid $actorId): void
    {
        $this->audit->record(new AuditEntry(
            self::ENTITY_TYPE,
            $declaration->getId(),
            $action,
            $actorId,
            // The declaration holds the amount, currency and day; the journal names them, never their values.
            ['fields' => ['amount', 'currency', 'method', 'paidOn'], 'status' => $declaration->getStatus()->value],
            $declaration->getCompany()->getId(),
        ));
    }

    public function auditActions(): array
    {
        return [
            self::CONFIRMED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::DECLARED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::REJECTED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
