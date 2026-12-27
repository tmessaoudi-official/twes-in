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
use App\Identity\Application\Account\ManageAccounts;
use App\Identity\Domain\Model\EmailChange;
use App\Identity\Domain\Repository\EmailChangeRepository;
use App\Identity\Domain\Repository\UserRepository;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/** The change of address an account waits on: read by its own screen, and taken back from there. */
final readonly class PendingEmailChange implements DeclaresAuditActions
{
    public const string TAKEN_BACK = 'account.email_change_taken_back';

    public function __construct(
        private UserRepository $users,
        private EmailChangeRepository $changes,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
    ) {
    }

    /** The one still open; null when none is. */
    public function of(Uuid $userId): ?EmailChange
    {
        $change = $this->changes->ofAccount($userId);

        return true === $change?->isOpenAt($this->clock->now()) ? $change : null;
    }

    /** Nothing waits afterwards, whether anything did: pressed twice, it answers the same. */
    public function takeBack(Uuid $userId): void
    {
        $this->transactions->run(function () use ($userId): void {
            if (null === $this->users->lockedOfId($userId)) {
                return;
            }
            $change = $this->changes->ofAccount($userId);
            if (null === $change) {
                return;
            }
            $this->changes->remove($change);
            $this->audit->record(new AuditEntry(ManageAccounts::ENTITY_TYPE, $userId, self::TAKEN_BACK, $userId, ['fields' => ['email']]));
        });
    }

    public function auditActions(): array
    {
        return [self::TAKEN_BACK => new Recorded(ManageAccounts::ENTITY_TYPE, AuditScope::Outside)];
    }
}
