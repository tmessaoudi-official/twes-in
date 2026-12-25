<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Mfa;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Identity\Application\Login\SwitchPasskeySignIn;
use App\Identity\Application\Mfa\Passkey\WorkingPasskeys;
use App\Identity\Application\Security\SecurityChange;
use App\Identity\Application\Security\SecurityNotices;
use App\Identity\Domain\Repository\PasskeyRepository;
use App\Identity\Domain\Repository\RecoveryCodeRepository;
use App\Identity\Domain\Repository\UserRepository;
use App\Identity\Domain\Repository\UserSessionRepository;
use App\Identity\Domain\ValueObject\Email;
use App\Shared\Application\Transactions;
use App\Tenancy\Application\Mfa\MfaRequirement;
use Psr\Clock\ClockInterface;

/**
 * The way back for an account that lost every factor it could sign in with, run by whoever runs the installation:
 * a required account (every operator) cannot remove its last factor on screen, and an operator's reset of another was
 * refused because it would make the operator a standing way round the second factor. What goes is the authenticator
 * and the recovery codes (and the passkeys when asked: one may live on the phone that was lost); every session ends,
 * and the next sign-in holds an account that must have a factor at the enrolment until it sets one up again. A passkey
 * kept is asked there instead, and an account nothing requires a factor of signs in with its password alone.
 */
final readonly class ReplaceSecondFactors implements DeclaresAuditActions
{
    public const string REPLACED = 'auth.second_factors_replaced';

    public function __construct(
        private UserRepository $users,
        private RecoveryCodeRepository $recoveryCodes,
        private PasskeyRepository $passkeys,
        private WorkingPasskeys $working,
        private MfaRequirement $requirement,
        private AuditTrail $audit,
        private Transactions $transactions,
        private SecurityNotices $notices,
        private ClockInterface $clock,
        private UserSessionRepository $sessions,
        private SwitchPasskeySignIn $passkeySignIn,
    ) {
    }

    /** @throws NoAccountHoldsAddress when no account holds that address */
    public function handle(Email $email, bool $withPasskeys): ReplacedSecondFactors
    {
        return $this->transactions->run(function () use ($email, $withPasskeys): ReplacedSecondFactors {
            $named = $this->users->ofEmail($email) ?? throw new NoAccountHoldsAddress();
            $user = $this->users->lockedOfId($named->getId()) ?? throw new NoAccountHoldsAddress();

            $authenticator = $user->hasTotp() || null !== $user->getTotpSecret();
            $codes = $this->recoveryCodes->countFor($user);
            $held = $this->passkeys->ofUser($user);
            $passkeys = $withPasskeys ? $held : [];
            $replaced = new ReplacedSecondFactors(
                $authenticator,
                $codes,
                \count($passkeys),
                $withPasskeys ? 0 : \count($held),
                $withPasskeys ? 0 : \count($this->working->anywhere($user)),
                $this->requirement->appliesTo($user),
            );
            if ($replaced->nothing()) {
                return $replaced;
            }

            $now = $this->clock->now();
            $user->disableTotp($now);
            $this->recoveryCodes->replaceAll($user, []);
            foreach ($passkeys as $passkey) {
                $this->passkeys->remove($passkey);
            }
            $user->rotateSecurityStamp($now);
            $this->users->save($user);
            $this->sessions->revokeEveryOf($user, $now);
            // Which kinds of factor went, never how many or which device: the trail says what happened, not what was held.
            $this->audit->record(new AuditEntry('user', $user->getId(), self::REPLACED, null, ['factors' => $replaced->kinds()]));
            $this->notices->tell($user->getId(), match (true) {
                $replaced->passkeysKept > 0 => SecurityChange::FactorsReplacedPasskeysKept,
                $replaced->required => SecurityChange::FactorsReplaced,
                default => SecurityChange::FactorsReplacedSecondStepOff,
            });
            $this->passkeySignIn->lapse($user, null);

            return $replaced;
        });
    }

    public function auditActions(): array
    {
        return [
            self::REPLACED => new Recorded('user', AuditScope::Outside),
        ];
    }
}
