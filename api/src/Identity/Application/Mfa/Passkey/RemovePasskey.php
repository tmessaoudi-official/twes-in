<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Mfa\Passkey;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Identity\Application\Login\SwitchPasskeySignIn;
use App\Identity\Application\Mfa\LastSecondFactor;
use App\Identity\Application\Mfa\PasskeysElsewhere;
use App\Identity\Application\Security\SecurityChange;
use App\Identity\Application\Security\SecurityNotices;
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Identity\Application\StepUp\StepUpRequired;
use App\Identity\Domain\Model\Passkey;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Repository\PasskeyRepository;
use App\Identity\Domain\Repository\UserRepository;
use App\Shared\Application\Transactions;
use App\Tenancy\Application\Mfa\MfaRequirement;
use Symfony\Component\Uid\Uuid;

/**
 * Forgets a passkey, typically a lost or replaced device. The last factor of an account that a company requires to have
 * one stays: removing it would put the account straight back behind the enrolment interstitial. So does the last one
 * that still answers beside others made on another name: they would be asked for and could not.
 */
final readonly class RemovePasskey implements DeclaresAuditActions
{
    public const string REMOVED = 'auth.passkey_removed';

    public function __construct(
        private UserRepository $users,
        private PasskeyRepository $passkeys,
        private WorkingPasskeys $working,
        private MfaRequirement $requirement,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ConfirmStepUp $stepUp,
        private SecurityNotices $notices,
        private SwitchPasskeySignIn $passkeySignIn,
    ) {
    }

    /**
     * @throws PasskeyNotFound   when the account has no such passkey
     * @throws LastSecondFactor  when it is the last factor a company requires
     * @throws PasskeysElsewhere when every passkey left would be one made on a name the installation has left
     * @throws StepUpRequired    when this sign-in has no fresh proof: a taken session must not strip the account's factors
     */
    public function handle(Uuid $userId, Uuid $passkeyId): void
    {
        // Refused before a proof is asked: one given for a removal that cannot happen would be asked for nothing.
        $this->refuseWhatCannotGo($this->users->ofId($userId), $passkeyId);
        if (!$this->stepUp->isRecent($userId)) {
            throw new StepUpRequired();
        }
        $this->transactions->run(function () use ($userId, $passkeyId): void {
            // Again under the account's lock: a company may have required a second factor while the proof was given, or
            // another session may be removing the only other passkey.
            [$user, $passkey] = $this->refuseWhatCannotGo($this->users->lockedOfId($userId), $passkeyId);

            $this->passkeys->remove($passkey);
            $this->audit->record(new AuditEntry('user', $user->getId(), self::REMOVED, $user->getId(), ['passkey' => $passkeyId->toRfc4122()]));
            $this->notices->tell($user->getId(), SecurityChange::PasskeyRemoved, $passkey->getName());
            $this->passkeySignIn->lapse($user, $user->getId());
        });
    }

    /** @return array{User, Passkey} */
    private function refuseWhatCannotGo(?User $user, Uuid $passkeyId): array
    {
        $passkey = null === $user ? null : $this->passkeys->ofUserAndId($user, $passkeyId);

        if (null === $user || null === $passkey) {
            throw new PasskeyNotFound();
        }

        if (!$user->hasTotp()) {
            $works = array_any($this->working->anywhere($user), static fn (Passkey $one): bool => $one->getId()->equals($passkey->getId()));
            $strands = $works && $this->working->leavesNoneThatWorks($user, $passkey);
            if ($this->requirement->appliesTo($user) && ($strands || 1 === $this->passkeys->countFor($user))) {
                throw new LastSecondFactor();
            }
            if ($strands) {
                throw new PasskeysElsewhere();
            }
        }

        return [$user, $passkey];
    }

    public function auditActions(): array
    {
        return [
            self::REMOVED => new Recorded('user', AuditScope::Outside),
        ];
    }
}
