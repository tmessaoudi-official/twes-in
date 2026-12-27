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
use App\Identity\Application\Account\AccountChanges;
use App\Identity\Application\Account\AccountNotFound;
use App\Identity\Application\Account\ManageAccounts;
use App\Identity\Application\PasswordHasher;
use App\Identity\Application\Security\SecurityChange;
use App\Identity\Application\Security\SecurityNotices;
use App\Identity\Application\Session\ManageSessions;
use App\Identity\Application\Session\SessionChanges;
use App\Identity\Domain\Model\EmailChange;
use App\Identity\Domain\Repository\EmailChangeRepository;
use App\Identity\Domain\Repository\PasswordResetRepository;
use App\Identity\Domain\Repository\UserRepository;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The code mailed to the new address comes back, typed where the change was asked: the account signs in with that
 * address from now on. The address it leaves is told so, every other session ends, and a reset link sent to the old
 * mailbox opens nothing any more.
 */
final readonly class ConfirmEmailChange implements DeclaresAuditActions
{
    public const string CHANGED = 'account.email_changed';

    public function __construct(
        private UserRepository $users,
        private EmailChangeRepository $changes,
        private PasswordResetRepository $resets,
        private PasswordHasher $hasher,
        private ManageSessions $sessions,
        private SessionChanges $sessionChanges,
        private AccountChanges $accounts,
        private SecurityNotices $notices,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
    ) {
    }

    public function handle(Uuid $userId, string $code, string $currentSessionId): EmailChangeAnswer
    {
        // What a wrong code spends is kept, so the answer comes out of the transaction rather than being thrown in it.
        $answer = $this->transactions->run(fn (): EmailChangeAnswer => $this->answered($userId, $code));
        if (EmailChangeAnswer::Changed === $answer) {
            $user = $this->users->ofId($userId) ?? throw new AccountNotFound(\sprintf('No account %s.', $userId->toRfc4122()));
            $this->sessions->endOthers($user, $currentSessionId);
        }

        return $answer;
    }

    private function answered(Uuid $userId, string $code): EmailChangeAnswer
    {
        $now = $this->clock->now();
        // Under the account's lock, so two codes typed at once are counted one after the other.
        $user = $this->users->lockedOfId($userId) ?? throw new AccountNotFound(\sprintf('No account %s.', $userId->toRfc4122()));
        $change = $this->changes->ofAccount($userId);
        if (null === $change || !$change->isOpenAt($now)) {
            return EmailChangeAnswer::Over;
        }
        if (!$this->isItsCode($change, $code)) {
            $change->noteWrongCode();
            $this->changes->save($change);

            return $change->isOpenAt($now) ? EmailChangeAnswer::WrongCode : EmailChangeAnswer::Over;
        }

        $this->changes->remove($change);
        if (null !== $this->users->ofEmail($change->getNewEmail())) {
            return EmailChangeAnswer::Taken;
        }

        $left = $user->getEmail();
        $user->changeEmail($change->getNewEmail(), $now);
        $this->users->save($user);
        foreach ($this->resets->openFor($user) as $open) {
            $this->resets->remove($open);
        }
        $this->audit->record(new AuditEntry(ManageAccounts::ENTITY_TYPE, $userId, self::CHANGED, $userId, ['fields' => ['email']]));
        $this->notices->tell($userId, SecurityChange::EmailChanged, to: $left);
        $this->accounts->said($userId, self::CHANGED);
        $this->sessionChanges->said($userId, SessionChanges::EMAIL_CHANGED);

        return EmailChangeAnswer::Changed;
    }

    private function isItsCode(EmailChange $change, string $code): bool
    {
        $hash = $change->getCodeHash();

        return null !== $hash && $this->hasher->verify($hash, $code);
    }

    public function auditActions(): array
    {
        return [self::CHANGED => new Recorded(ManageAccounts::ENTITY_TYPE, AuditScope::Outside)];
    }
}
