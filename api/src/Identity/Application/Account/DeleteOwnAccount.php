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
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Identity\Application\StepUp\StepUpRequired;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Repository\UserRepository;
use App\Identity\Domain\Repository\UserSessionRepository;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A person asks for their own account to be deleted, having just proved who they are. The account closes at once (every
 * session ends), a mail says when the deletion is final, and signing in again before then takes it back
 * (RecordSuccessfulLogin); FinalizeAccountDeletions deletes it after that moment, whatever the platform's days become. The only owner of a
 * company is refused with those companies named, and so is a platform operator.
 */
final readonly class DeleteOwnAccount implements DeclaresAuditActions
{
    public const string REQUESTED = 'account.deletion_requested';
    public const string CANCELLED = 'account.deletion_cancelled';

    public function __construct(
        private UserRepository $users,
        private CompaniesOwnedAlone $ownedAlone,
        private ConfirmStepUp $stepUp,
        private ReadSetting $settings,
        private AccountDeletionMails $mails,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
        private UserSessionRepository $sessions,
    ) {
    }

    /**
     * When the deletion becomes final.
     *
     * @throws StepUpRequired
     * @throws SoleOwner
     * @throws OperatorAccount
     */
    public function request(Uuid $userId): \DateTimeImmutable
    {
        // Refused before a proof is asked: one given for a deletion that cannot happen would be asked for nothing.
        $this->refuseWhatCannotGo($this->users->ofId($userId), $userId);
        if (!$this->stepUp->isRecent($userId)) {
            throw new StepUpRequired();
        }
        $days = $this->days();

        return $this->transactions->run(function () use ($userId, $days): \DateTimeImmutable {
            // Again under the lock: a company may have been left to this person alone while the proof was given.
            $user = $this->refuseWhatCannotGo($this->users->lockedOfId($userId), $userId);
            $now = $this->clock->now();
            $finalAt = $now->modify(\sprintf('+%d days', $days));
            $user->requestDeletion($now, $finalAt);
            $this->users->save($user);
            $this->sessions->revokeEveryOf($user, $now);
            $this->audit->record(new AuditEntry(ManageAccounts::ENTITY_TYPE, $userId, self::REQUESTED, $userId, []));
            // Queued with the change, never sent after it: a mail server out of reach then would fail a deletion made.
            $this->mails->queue($userId, $days, $finalAt);

            return $finalAt;
        });
    }

    private function refuseWhatCannotGo(?User $user, Uuid $userId): User
    {
        if (null === $user) {
            throw new AccountNotFound(\sprintf('No account %s.', $userId->toRfc4122()));
        }
        if ($user->isPlatformOperator()) {
            throw new OperatorAccount('A platform operator\'s account is deactivated by another operator.');
        }
        $alone = $this->ownedAlone->of($userId);
        if ([] !== $alone) {
            throw new SoleOwner($alone);
        }

        return $user;
    }

    private function days(): int
    {
        $days = $this->settings->value(new SettingContext(), AccountDeletionSettings::DAYS);
        if (!\is_int($days)) {
            throw new \UnexpectedValueException('The days before an account deletion is final are not a number.');
        }

        return $days;
    }

    public function auditActions(): array
    {
        return [
            self::REQUESTED => new Recorded(ManageAccounts::ENTITY_TYPE, AuditScope::Outside),
        ];
    }
}
