<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Account;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Identity\Application\Session\SessionChanges;
use App\Identity\Domain\Repository\UserRepository;
use App\Shared\Application\Transactions;
use App\Shared\Domain\Service\TypedText;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A person writes their own name again, under the rule it met when they joined. No proof is asked: a name opens
 * nothing. What is already written keeps the one it was written with (a document's seller, the journal's copy); the
 * lists showing the account read the new one at once, and the journal says that the name changed, never either name.
 */
final readonly class RenameAccount implements DeclaresAuditActions
{
    public const string RENAMED = 'account.renamed';
    /** As long as at joining (SignupResource, InvitationResource): the column's own length. */
    public const int MAX_LENGTH = 120;

    public function __construct(
        private UserRepository $users,
        private AccountChanges $accounts,
        private SessionChanges $sessions,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
    ) {
    }

    /** @throws AccountNameRefused */
    public function handle(Uuid $userId, string $typed): void
    {
        $displayName = TypedText::trimmed($typed);
        if ('' === $displayName) {
            throw new AccountNameRefused(AccountNameRefused::MISSING);
        }
        if (mb_strlen($displayName) > self::MAX_LENGTH) {
            throw new AccountNameRefused(AccountNameRefused::TOO_LONG);
        }

        $this->transactions->run(function () use ($userId, $displayName): void {
            $user = $this->users->lockedOfId($userId) ?? throw new AccountNotFound(\sprintf('No account %s.', $userId->toRfc4122()));
            if ($displayName === $user->getDisplayName()) {
                return;
            }
            $user->rename($displayName, $this->clock->now());
            $this->users->save($user);
            $this->audit->record(new AuditEntry(ManageAccounts::ENTITY_TYPE, $userId, self::RENAMED, $userId, ['fields' => ['display_name']]));
            $this->accounts->said($userId, self::RENAMED);
            $this->sessions->said($userId, SessionChanges::RENAMED);
        });
    }

    public function auditActions(): array
    {
        return [self::RENAMED => new Recorded(ManageAccounts::ENTITY_TYPE, AuditScope::Outside)];
    }
}
