<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Account\Email;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Identity\Application\Account\AccountNotFound;
use App\Identity\Application\Account\ManageAccounts;
use App\Identity\Application\Security\SecurityChange;
use App\Identity\Application\Security\SecurityNotices;
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Identity\Application\StepUp\StepUpRequired;
use App\Identity\Domain\Model\EmailChange;
use App\Identity\Domain\Repository\EmailChangeRepository;
use App\Identity\Domain\Repository\UserRepository;
use App\Identity\Domain\ValueObject\Email;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * A person asks to sign in with another address. The address in force stays until a code mailed to the new one comes
 * back, is told of the request at once, and whoever asks has just proved who they are: a session left open is not enough
 * to take an account to another mailbox. An address that already has an account is answered as any other, here and in the
 * time it takes; only that mailbox learns of it.
 */
final readonly class AskEmailChange implements DeclaresAuditActions
{
    public const string ASKED = 'account.email_change_asked';

    public function __construct(
        private UserRepository $users,
        private EmailChangeRepository $changes,
        private EmailChangeCodes $codes,
        private ConfirmStepUp $stepUp,
        private SecurityNotices $notices,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
        #[Autowire(param: 'app.email_change.valid_for')]
        private string $validFor,
    ) {
    }

    /**
     * What may be asked for, before anything is counted or written.
     *
     * @throws EmailChangeRefused
     * @throws StepUpRequired
     */
    public function checked(Uuid $userId, string $typed): Email
    {
        $user = $this->users->ofId($userId) ?? throw new AccountNotFound(\sprintf('No account %s.', $userId->toRfc4122()));
        try {
            $email = Email::fromString($typed);
        } catch (\InvalidArgumentException $malformed) {
            throw new EmailChangeRefused(EmailChangeRefused::MALFORMED, 'Write an e-mail address as name@domain.extension.', $malformed);
        }
        if ($email->equals($user->getEmail())) {
            throw new EmailChangeRefused(EmailChangeRefused::UNCHANGED, 'This is already the address the account signs in with.');
        }
        if (!$this->stepUp->isRecent($userId)) {
            throw new StepUpRequired();
        }

        return $email;
    }

    /** Asking again replaces the change that waited, its code with it. */
    public function handle(Uuid $userId, Email $email): EmailChange
    {
        return $this->transactions->run(function () use ($userId, $email): EmailChange {
            $user = $this->users->lockedOfId($userId) ?? throw new AccountNotFound(\sprintf('No account %s.', $userId->toRfc4122()));
            $waiting = $this->changes->ofAccount($userId);
            if (null !== $waiting) {
                $this->changes->remove($waiting);
            }
            $change = new EmailChange($user, $email, $this->clock->now(), new \DateInterval($this->validFor));
            $this->changes->save($change);
            $this->codes->queue($change->getId());
            $this->notices->tell($userId, SecurityChange::EmailChangeAsked, to: $user->getEmail());
            $this->audit->record(new AuditEntry(ManageAccounts::ENTITY_TYPE, $userId, self::ASKED, $userId, ['fields' => ['email']]));

            return $change;
        });
    }

    public function auditActions(): array
    {
        return [self::ASKED => new Recorded(ManageAccounts::ENTITY_TYPE, AuditScope::Outside)];
    }
}
