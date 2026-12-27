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
use App\Identity\Domain\Repository\UserRepository;
use App\Licensing\Domain\Exception\InvalidPayment;
use App\Licensing\Domain\Exception\InvalidSubscription;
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
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Cash and transfers (docs/SPEC.md § 7, 2026-09-17): a company declares what it paid, the operator confirms or rejects
 * it, and only a confirmation carries the covered time forward. One declaration waits at a time, so a company cannot
 * keep itself open by declaring again and again; a declaration held the lock off for the hold days either way, and a
 * rejection ends that at once. Its company may withdraw it while it waits, which ends the hold too: the one declared
 * next takes the hold up where it started, never a new one.
 *
 * Who is told is told through the notification centre, in the declaration's or the decision's own unit: its mails are
 * queued there, so a mail server out of reach delays them and fails nothing, and nothing is told of a change that
 * rolled back.
 */
final readonly class ManagePayments implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'payment_declaration';
    public const string DECLARED = 'subscription.payment_declared';
    public const string CONFIRMED = 'subscription.payment_confirmed';
    public const string REJECTED = 'subscription.payment_rejected';
    public const string WITHDRAWN = 'subscription.payment_withdrawn';
    /** What the operator and the company's owners see in their notification centre. */
    public const string NOTIFICATION_DECLARED = 'subscription.payment_declared';
    public const string NOTIFICATION_DECIDED = 'subscription.payment_decided';
    public const string NOTIFICATION_WITHDRAWN = 'subscription.payment_withdrawn';

    public function __construct(
        private PaymentDeclarationRepository $declarations,
        private SubscriptionRepository $subscriptions,
        private UserRepository $users,
        private Notifications $notifications,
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
        $subscription = $this->subscriptions->ofCompany($company->getId()) ?? throw new SubscriptionNotManaged('This company has no subscription to pay for.');
        if (!$this->scales->knows($payment->currency)) {
            throw new InvalidPayment('currency', 'An ISO 4217 code.', 'unknown_currency');
        }
        if (null !== $this->declarations->openOfCompany($company->getId())) {
            throw new PaymentAlreadyDeclared('A payment is already waiting for a decision.');
        }

        $before = $this->declarations->ofCompany($company->getId(), 1)[0] ?? null;
        $holdSince = $before?->holdHandedOn($subscription->getTerms()->coveredUntil());

        return $this->transactions->run(function () use ($company, $payment, $userId, $holdSince): PaymentDeclaration {
            $declaration = new PaymentDeclaration($company, $payment, $userId, $this->clock->now(), $holdSince);
            $this->declarations->save($declaration);
            $this->record($declaration, self::DECLARED, $userId);
            $this->tellOperators($declaration, self::NOTIFICATION_DECLARED);

            return $declaration;
        });
    }

    /**
     * The company takes back what it declared, before the operator answers: the hold it gave ends at once.
     *
     * @throws PaymentNotFound when the company declared no such payment
     * @throws InvalidPayment  when it was already decided or withdrawn
     */
    public function withdraw(Company $company, Uuid $declarationId, Uuid $userId): PaymentDeclaration
    {
        return $this->transactions->run(function () use ($company, $declarationId, $userId): PaymentDeclaration {
            // Held and read afresh, as a decision holds it: whichever of the two comes second is refused.
            $declaration = $this->declarations->lockedOfId($declarationId);
            if (null === $declaration || !$declaration->getCompany()->getId()->equals($company->getId())) {
                throw new PaymentNotFound('No such payment declaration.');
            }
            $declaration->withdraw($userId, $this->clock->now());
            $this->declarations->save($declaration);
            $this->record($declaration, self::WITHDRAWN, $userId);
            $this->tellOperators($declaration, self::NOTIFICATION_WITHDRAWN);

            return $declaration;
        });
    }

    /**
     * @param int $periods how many billing periods the payment covers; ignored when it is rejected
     *
     * @throws PaymentNotFound
     * @throws InvalidPayment      when it was already decided or withdrawn, or confirmed for a company with no subscription left
     * @throws InvalidSubscription when the periods would carry the covered time past the last day it may reach
     */
    public function decide(Uuid $declarationId, bool $confirmed, Uuid $operatorId, ?string $note = null, int $periods = 1): PaymentDeclaration
    {
        return $this->transactions->run(function () use ($declarationId, $confirmed, $operatorId, $note, $periods): PaymentDeclaration {
            // Held and read afresh: a declaration decided since it was read is refused, never decided twice.
            $declaration = $this->declarations->lockedOfId($declarationId) ?? throw new PaymentNotFound('No such payment declaration.');
            $now = $this->clock->now();
            $confirmed ? $declaration->confirm($operatorId, $now, $note, $periods) : $declaration->reject($operatorId, $now, $note);
            if ($confirmed) {
                $this->coverPaidPeriods($declaration, $periods, $now);
            }
            $this->declarations->save($declaration);
            $this->record($declaration, $confirmed ? self::CONFIRMED : self::REJECTED, $operatorId);
            $this->tellOwners($declaration);

            return $declaration;
        });
    }

    private function coverPaidPeriods(PaymentDeclaration $declaration, int $periods, \DateTimeImmutable $now): void
    {
        // Stopped between the declaration and the decision, there is nothing to extend, and a payment is never said
        // confirmed for periods counted nowhere; revised since, it is carried forward as it is now.
        $subscription = $this->subscriptions->lockedOfCompany($declaration->getCompany()->getId())
            ?? throw new InvalidPayment('', 'This company has no subscription any more: set its terms again to confirm the payment, or reject it.', InvalidPayment::NOTHING_TO_COVER);
        $subscription->coverPeriods($periods, $now);
        $this->subscriptions->save($subscription);
    }

    private function tellOperators(PaymentDeclaration $declaration, string $type): void
    {
        $company = $declaration->getCompany();
        foreach ($this->users->platformOperators() as $operator) {
            $this->notifications->publish(new Notification(
                'user:'.$operator->getId()->toRfc4122(),
                $type,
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
        // Told to whom the company chose, its owners unless it widened that.
        $this->notifications->publish(new Notification(
            'company:'.$company->getId()->toRfc4122(),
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
        ));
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
            self::WITHDRAWN => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
