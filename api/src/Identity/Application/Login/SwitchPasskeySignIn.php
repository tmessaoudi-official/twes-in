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
use App\Identity\Application\Mfa\Passkey\WorkingPasskeys;
use App\Identity\Application\Security\SecurityChange;
use App\Identity\Application\Security\SecurityNotices;
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Identity\Application\StepUp\StepUpRequired;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Repository\UserRepository;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Its owner lets a passkey alone sign their account in, or stops it. Switching it on is a new way into the account, so it
 * waits for a fresh proof of who is at the screen, as adding a passkey does; switching it off takes a way in away and
 * asks nothing. Either is told to the owner by mail, once, when it changes something. It goes off by itself with what it
 * stands on, the authenticator and a passkey that can sign in alone, so factors set up afresh never bring it back.
 */
final readonly class SwitchPasskeySignIn implements DeclaresAuditActions
{
    public const string ON = 'auth.passkey_sign_in_on';
    public const string OFF = 'auth.passkey_sign_in_off';

    public function __construct(
        private UserRepository $users,
        private WorkingPasskeys $passkeys,
        private ReadSetting $settings,
        private ConfirmStepUp $stepUp,
        private AuditTrail $audit,
        private Transactions $transactions,
        private SecurityNotices $notices,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws StepUpRequired       when switching it on without a fresh proof
     * @throws PasskeySignInRefused when it cannot be switched on for this account
     */
    public function handle(Uuid $userId, bool $on): void
    {
        $now = $this->clock->now();
        if ($on) {
            // Read before a proof is asked: a switch already on asks for nothing, and one that cannot be switched on is
            // refused rather than proved for nothing.
            $user = $this->signedIn($this->users->ofId($userId));
            if ($user->signsInWithPasskey()) {
                return;
            }
            $this->mayBeSwitchedOn($user);
            if (!$this->stepUp->isRecent($userId)) {
                throw new StepUpRequired();
            }
        }
        $this->transactions->run(function () use ($userId, $on, $now): void {
            $user = $this->signedIn($this->users->lockedOfId($userId));
            if ($user->signsInWithPasskey() === $on) {
                return;
            }
            // Again under the row's lock: the installation may have stopped allowing it, or the app or the passkey it
            // needs have gone, while the proof was given.
            if ($on) {
                $this->mayBeSwitchedOn($user);
            }
            $this->turn($user, $on, $user->getId(), $now);
        });
    }

    /**
     * Off, when what it stands on has just gone: called with the account's row locked, inside the change that took a
     * factor away and after it. Says nothing where the switch is already off or both still stand.
     */
    public function lapse(User $user, ?Uuid $actor): void
    {
        if ($user->signsInWithPasskey() && !($user->hasTotp() && $this->holdsAWayIn($user))) {
            $this->turn($user, false, $actor, $this->clock->now());
        }
    }

    private function turn(User $user, bool $on, ?Uuid $actor, \DateTimeImmutable $now): void
    {
        $user->allowPasskeySignIn($on, $now);
        $this->users->save($user);
        $this->audit->record(new AuditEntry('user', $user->getId(), $on ? self::ON : self::OFF, $actor));
        $this->notices->tell($user->getId(), $on ? SecurityChange::PasskeySignInOn : SecurityChange::PasskeySignInOff);
    }

    /** Whether the installation allows it at all, whoever asks. */
    public function allowedHere(): bool
    {
        return true === $this->settings->value(new SettingContext(), PasskeySignInSettings::ALLOWED);
    }

    private function signedIn(?User $user): User
    {
        return $user ?? throw new \LogicException('The switch is the signed-in account\'s own.');
    }

    private function mayBeSwitchedOn(User $user): void
    {
        if (!$this->allowedHere()) {
            throw new PasskeySignInRefused(PasskeySignInRefused::OFF);
        }
        if (!$user->hasTotp()) {
            throw new PasskeySignInRefused(PasskeySignInRefused::NEEDS_AUTHENTICATOR);
        }
        if (!$this->holdsAWayIn($user)) {
            throw new PasskeySignInRefused(PasskeySignInRefused::NEEDS_PASSKEY);
        }
    }

    /** A passkey that can sign in alone, at one of the installation's addresses. One made before the browser was asked says nothing of where it lives, and may well be on the device. */
    private function holdsAWayIn(User $user): bool
    {
        foreach ($this->passkeys->anywhere($user) as $passkey) {
            if (false !== $passkey->isDiscoverable()) {
                return true;
            }
        }

        return false;
    }

    public function auditActions(): array
    {
        return [
            self::ON => new Recorded('user', AuditScope::Outside),
            self::OFF => new Recorded('user', AuditScope::Outside),
        ];
    }
}
