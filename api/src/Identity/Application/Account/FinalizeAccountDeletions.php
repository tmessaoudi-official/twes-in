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
use App\Audit\Application\JournalAddresses;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Identity\Domain\Repository\UserRepository;
use App\Settings\Application\ForgetSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Uid\Uuid;

/**
 * Deletes the accounts whose deletion is final, by the moment their owner was told when asking, each in a transaction of
 * its own, so one that fails keeps none of the others waiting. What is only the account's goes with it in the
 * database (sessions, factors, memberships, its notifications), its preferences go too, and its address leaves the journal; every entry about it stays, under an id that no longer
 * names anyone. The records a company keeps (an invoice issued, a payment recorded) keep that id as well, and a record
 * that copied its name beside the id forgets the name unless an issued document printed it (`KeepsAccountNames`). An
 * account that has become a company's only owner since it asked is kept, for that company would be left with no one to
 * run it: tried again the next night, or, where the platform says so, its request withdrawn and the person told which
 * companies keep them (`account.deletion_withdrawn_when_sole_owner`).
 */
final readonly class FinalizeAccountDeletions implements DeclaresAuditActions
{
    public const string DELETED = 'account.deleted';
    /** A deletion the nightly run gave up on: the account became a company's only owner and the platform withdraws then. */
    public const string WITHDRAWN = 'account.deletion_withdrawn';

    /** @param iterable<KeepsAccountNames> $names */
    public function __construct(
        private UserRepository $users,
        private CompaniesOwnedAlone $ownedAlone,
        private JournalAddresses $journal,
        private ForgetSettings $settings,
        private ReadSetting $readSetting,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
        private AccountDeletionMails $mails,
        private AccountChanges $changes,
        private PassFailures $failures,
        #[AutowireIterator(KeepsAccountNames::TAG)] private iterable $names,
    ) {
    }

    /** @return array{deleted: int, kept: int} how many accounts were deleted, and how many kept as a company's only owner */
    public function handle(): array
    {
        $days = $this->readSetting->value(new SettingContext(), AccountDeletionSettings::DAYS);
        if (!\is_int($days)) {
            throw new \UnexpectedValueException('The days before an account deletion is final are not a number.');
        }
        $withdraw = true === $this->readSetting->value(new SettingContext(), AccountDeletionSettings::WITHDRAWN_WHEN_SOLE_OWNER);
        $deleted = $kept = 0;
        foreach ($this->users->deletionsDue($this->clock->now(), $days) as $due) {
            $userId = $due->getId();
            try {
                $done = $this->finalize($userId, $withdraw, $days);
            } catch (\Throwable $failure) {
                $this->failures->letGo($failure, 'The account {account} asked to be deleted could not be: {reason}', ['account' => $userId->toRfc4122()]);

                continue;
            }
            $deleted += true === $done ? 1 : 0;
            $kept += false === $done ? 1 : 0;
        }

        return ['deleted' => $deleted, 'kept' => $kept];
    }

    /** @return bool|null whether it was deleted, false when kept as a company's only owner; null when not due any more */
    private function finalize(Uuid $userId, bool $withdraw, int $days): ?bool
    {
        return $this->transactions->run(function () use ($userId, $withdraw, $days): ?bool {
            // Before the account's own row, the order a change of role takes them in: an owner stepping down now
            // waits, or has already left this account the company's only owner.
            $this->ownedAlone->hold($userId);
            $user = $this->users->lockedOfId($userId);
            // Signed in again since the list was read: taken back, or asked anew with a moment of its own.
            if (null === $user || !$user->isDeletionDue($this->clock->now(), $days)) {
                return null;
            }
            $alone = $this->ownedAlone->of($userId);
            if ([] !== $alone) {
                if ($withdraw) {
                    $user->cancelDeletion($this->clock->now());
                    $this->users->save($user);
                    $this->audit->record(new AuditEntry(ManageAccounts::ENTITY_TYPE, $userId, self::WITHDRAWN, null));
                    // Queued with the withdrawal, never sent after it: a mail server out of reach then would lose
                    // the mail and stop the run before the accounts after this one.
                    $this->mails->queueKept($userId, \array_map(static fn (OwnedAlone $one): string => $one->name, $alone));
                }

                return false;
            }
            $address = $user->getEmail()->value;
            $this->settings->at(SettingAddress::user($userId));
            foreach ($this->names as $keeper) {
                $keeper->forgetNameOf($userId);
            }
            // Before its memberships go with it: they say which companies list it.
            $this->changes->said($userId, self::DELETED);
            $this->users->remove($user);
            $this->audit->record(new AuditEntry(ManageAccounts::ENTITY_TYPE, $userId, self::DELETED, null));
            $this->journal->erase($address);

            return true;
        });
    }

    public function auditActions(): array
    {
        return [
            self::DELETED => new Recorded(ManageAccounts::ENTITY_TYPE, AuditScope::Outside),
            self::WITHDRAWN => new Recorded(ManageAccounts::ENTITY_TYPE, AuditScope::Outside),
        ];
    }
}
