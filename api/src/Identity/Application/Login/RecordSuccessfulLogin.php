<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Login;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Identity\Application\Account\DeleteOwnAccount;
use App\Identity\Application\Account\ManageAccounts;
use App\Identity\Domain\Repository\UserRepository;
use App\Shared\Application\CurrentCompany;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Once the password has been accepted: the counters reset, the account's and this address's, the login is dated, and the
 * row names the session company.
 */
final readonly class RecordSuccessfulLogin implements DeclaresAuditActions
{
    public function __construct(
        private UserRepository $users,
        private AuditTrail $audit,
        private CurrentCompany $currentCompany,
        private ClockInterface $clock,
        private PasswordLock $lock,
        private Transactions $transactions,
    ) {
    }

    public function handle(Uuid $userId): void
    {
        $this->transactions->run(fn () => $this->record($userId));
    }

    private function record(Uuid $userId): void
    {
        // Under the row's lock: the guesses it forgets are those counted by now, not when this request read the account.
        $user = $this->users->lockedOfId($userId) ?? throw new \DomainException('A login succeeded for a user that does not exist.');
        $now = $this->clock->now();
        $user->recordSuccessfulLogin($now);
        $this->lock->forgetHere($userId);
        // Signing in again before the deletion a person asked for is final takes it back: the mail says so.
        $cancelled = $user->isDeletionPending();
        if ($cancelled) {
            $user->cancelDeletion($now);
        }
        $this->users->save($user);
        $this->audit->record(new AuditEntry(LoginAudit::ENTITY_TYPE, $userId, LoginAudit::LOGIN, $userId, [], $this->currentCompany->id()));
        if ($cancelled) {
            $this->audit->record(new AuditEntry(ManageAccounts::ENTITY_TYPE, $userId, DeleteOwnAccount::CANCELLED, $userId));
        }
    }

    public function auditActions(): array
    {
        return [
            DeleteOwnAccount::CANCELLED => new Recorded(ManageAccounts::ENTITY_TYPE, AuditScope::Outside),
            LoginAudit::LOGIN => new Recorded(LoginAudit::ENTITY_TYPE, AuditScope::Either),
        ];
    }
}
