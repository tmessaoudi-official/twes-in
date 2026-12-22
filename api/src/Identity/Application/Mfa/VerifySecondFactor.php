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
use App\Identity\Application\SecretCipher;
use App\Identity\Application\TotpCodes;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\Repository\RecoveryCodeRepository;
use App\Identity\Domain\Repository\UserRepository;
use App\Identity\Domain\ValueObject\RecoveryCode;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Completes a login that owed a second factor.
 *
 * One field accepts either a six-digit code or a recovery code, because the two are told apart by their shape
 * and asking the person which kind they are holding buys nothing. Whichever it is, it is spent on use: a TOTP
 * timestep cannot be replayed inside its window, and a recovery code is deleted. The account's row is locked while the
 * code is checked and spent, so two requests racing one code take turns and the second finds it spent; a refusal is
 * raised once that transaction has committed, so its audit row stays.
 */
final readonly class VerifySecondFactor implements DeclaresAuditActions
{
    public const string VERIFIED = 'auth.mfa_verified';
    public const string FAILED = 'auth.mfa_failed';
    public const string RECOVERY_USED = 'auth.recovery_code_used';

    public function __construct(
        private UserRepository $users,
        private RecoveryCodeRepository $recoveryCodes,
        private TotpCodes $totp,
        private SecretCipher $cipher,
        private AuditTrail $audit,
        private SecondFactors $secondFactors,
        private Transactions $transactions,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws SecondFactorRefused    when the code is wrong, spent or there is no factor
     * @throws SecondFactorUnreadable when neither a recovery code nor the stored secret, which the current key cannot read, verifies
     */
    public function handle(Uuid $userId, string $code): User
    {
        $now = $this->clock->now();
        $outcome = $this->transactions->run(fn (): User|SecondFactorRefused|SecondFactorUnreadable => $this->spend($userId, $code, $now));

        if ($outcome instanceof User) {
            return $outcome;
        }

        throw $outcome;
    }

    private function spend(Uuid $userId, string $code, \DateTimeImmutable $now): User|SecondFactorRefused|SecondFactorUnreadable
    {
        $user = $this->users->lockedOfId($userId);

        if (null === $user || !$this->secondFactors->has($user)) {
            // Nothing to verify against. Audited without a user id, because there may not be one.
            $this->audit->record(new AuditEntry('user', $user?->getId(), self::FAILED, null, ['reason' => 'no_factor']));

            return new SecondFactorRefused();
        }

        $totp = $this->spendTotp($user, $code, $now);

        // A recovery code is tried even when the secret cannot be read: after a key rotation it is the way back in.
        if (true === $totp || $this->spendRecoveryCode($user, $code)) {
            $this->users->save($user);

            return $user;
        }

        if (null === $totp) {
            // Already audited as unreadable_secret, so not audited again as a bad code. What this lets through
            // uncounted is a wrong recovery code on such an account: ten characters of a 31-letter alphabet, which the
            // verify limiter's pacing leaves out of reach, unlike the million six-digit codes the lock exists for.
            return new SecondFactorUnreadable();
        }

        $this->audit->record(new AuditEntry('user', $user->getId(), self::FAILED, $user->getId(), ['reason' => 'bad_code']));

        return new SecondFactorRefused();
    }

    /** True when the code verified and is now spent, false when it did not, null when the stored secret cannot be read. */
    private function spendTotp(User $user, string $code, \DateTimeImmutable $now): ?bool
    {
        $secret = $user->getTotpSecret();

        // One begun and never confirmed is no factor yet: beside a passkey, it would be read as an app in force.
        if (null === $secret || !$user->hasTotp()) {
            return false;
        }

        try {
            $timestep = $this->totp->verify($this->cipher->decrypt($secret), $code, $now);
        } catch (\RuntimeException) {
            // The stored secret cannot be read with the current key: APP_MFA_KEY rotated, the secrets not yet
            // resealed (`app:keys:rotate-mfa`). Refusing is right; pretending the code was wrong is not, so it is audited apart.
            $this->audit->record(new AuditEntry('user', $user->getId(), self::FAILED, $user->getId(), ['reason' => 'unreadable_secret']));

            return null;
        }

        if (null === $timestep) {
            return false;
        }

        try {
            $user->useTotpTimestep($timestep, $now);
        } catch (\DomainException) {
            // Arithmetically valid but already spent: a replay inside the same window.
            $this->audit->record(new AuditEntry('user', $user->getId(), self::FAILED, $user->getId(), ['reason' => 'replayed']));

            return false;
        }

        $this->audit->record(new AuditEntry('user', $user->getId(), self::VERIFIED, $user->getId(), ['method' => 'totp']));

        return true;
    }

    private function spendRecoveryCode(User $user, string $code): bool
    {
        $entry = $this->recoveryCodes->unspent($user, RecoveryCode::hashOf($code));

        if (null === $entry) {
            return false;
        }

        $this->recoveryCodes->spend($entry);
        $this->audit->record(new AuditEntry('user', $user->getId(), self::RECOVERY_USED, $user->getId(), [
            // What is left, so the SPA can say "two codes remaining" without a second round trip.
            'remaining' => $this->recoveryCodes->countFor($user),
        ]));

        return true;
    }

    public function auditActions(): array
    {
        return [
            self::FAILED => new Recorded('user', AuditScope::Outside),
            self::VERIFIED => new Recorded('user', AuditScope::Outside),
            self::RECOVERY_USED => new Recorded('user', AuditScope::Outside),
        ];
    }
}
