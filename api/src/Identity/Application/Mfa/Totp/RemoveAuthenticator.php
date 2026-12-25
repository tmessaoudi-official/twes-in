<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Mfa\Totp;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Identity\Application\Login\SwitchPasskeySignIn;
use App\Identity\Application\Mfa\Passkey\WorkingPasskeys;
use App\Identity\Application\Mfa\PasskeysElsewhere;
use App\Identity\Application\Security\SecurityChange;
use App\Identity\Application\Security\SecurityNotices;
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Identity\Application\StepUp\StepUpRequired;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Repository\UserRepository;
use App\Shared\Application\Transactions;
use App\Tenancy\Application\Mfa\MfaRequirement;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Forgets the account's authenticator app, typically a phone lost or replaced: another is then enrolled as the first
 * was. An account that must carry a second factor, an operator's or a member's of a company requiring one, keeps it
 * whatever passkeys stand beside it: a phone changed is a replacement there, which never leaves the account without one.
 * Nor does it go while the only passkeys beside it were made on another name: the sign-in would ask one that cannot answer.
 */
final readonly class RemoveAuthenticator implements DeclaresAuditActions
{
    public const string REMOVED = 'auth.totp_removed';

    public function __construct(
        private UserRepository $users,
        private MfaRequirement $requirement,
        private WorkingPasskeys $passkeys,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ConfirmStepUp $stepUp,
        private SecurityNotices $notices,
        private ClockInterface $clock,
        private SwitchPasskeySignIn $passkeySignIn,
    ) {
    }

    /**
     * @throws AuthenticatorNotEnrolled when the account has no authenticator in force
     * @throws AuthenticatorRequired    when the account must carry a second factor
     * @throws PasskeysElsewhere        when the account's passkeys were all made on a name the installation has left
     * @throws StepUpRequired           when this sign-in has no fresh proof: a taken session must not strip the account's factors
     */
    public function handle(Uuid $userId): void
    {
        // Refused before a proof is asked: one given for a removal that cannot happen would be asked for nothing.
        $this->refuseWhatCannotGo($this->users->ofId($userId));
        if (!$this->stepUp->isRecent($userId)) {
            throw new StepUpRequired();
        }
        $this->transactions->run(function () use ($userId): void {
            // Again under the account's lock: a company may have required it while the proof was given, or another
            // session have removed it.
            $user = $this->refuseWhatCannotGo($this->users->lockedOfId($userId));

            $user->disableTotp($this->clock->now());
            $this->users->save($user);
            $this->audit->record(new AuditEntry('user', $user->getId(), self::REMOVED, $user->getId(), []));
            $this->notices->tell($user->getId(), SecurityChange::AuthenticatorRemoved);
            $this->passkeySignIn->lapse($user, $user->getId());
        });
    }

    private function refuseWhatCannotGo(?User $user): User
    {
        if (null === $user || !$user->hasTotp()) {
            throw new AuthenticatorNotEnrolled();
        }

        if ($this->requirement->appliesTo($user)) {
            throw new AuthenticatorRequired();
        }

        if ($this->passkeys->leavesNoneThatWorks($user)) {
            throw new PasskeysElsewhere();
        }

        return $user;
    }

    public function auditActions(): array
    {
        return [
            self::REMOVED => new Recorded('user', AuditScope::Outside),
        ];
    }
}
