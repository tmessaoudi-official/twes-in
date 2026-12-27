<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Domain\Model;

use App\Identity\Domain\ValueObject\Email;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A person who can sign in. Company membership is a Tenancy concern (Membership); platform operators are
 * flagged here because their scope sits outside every company. The security token Symfony keeps is a
 * snapshot of this aggregate (Infrastructure\Security\SecurityUser), never the aggregate itself.
 */
#[ORM\Entity]
#[ORM\Table(name: '"user"')]
#[ORM\UniqueConstraint(name: 'uniq_user_email', columns: ['email'])]
#[ORM\Index(name: 'idx_user_deletion_requested', columns: ['deletion_requested_at'], options: ['where' => '(deletion_requested_at IS NOT NULL)'])]
class User
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\Column(type: 'email', length: 254)]
    private Email $email;

    #[ORM\Column(length: 255)]
    private string $passwordHash = '';

    #[ORM\Column(length: 120)]
    private string $displayName;

    #[ORM\Column(length: 35)]
    private string $locale;

    #[ORM\Column]
    private bool $isActive = true;

    #[ORM\Column]
    private bool $isPlatformOperator = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastLoginAt = null;

    #[ORM\Column]
    private int $failedLoginCount = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lockedUntil = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $passwordChangedAt = null;

    /** When the person asked for the account to be deleted: until the nightly run deletes it, signing in takes it back. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deletionRequestedAt = null;

    /** When that deletion is final, as the person was told; null for one asked before it was kept. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deletionFinalAt = null;

    /**
     * Ciphertext, never the secret itself: a TOTP secret cannot be a digest, because verifying a code needs
     * the secret back. The `SecretCipher` port does the encrypting; the domain only ever holds the opaque
     * value it was handed (ruling of 2026-09-10).
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $totpSecret = null;

    /** Null while an enrolment is pending: a secret is not a second factor until one real code has proved it. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $totpConfirmedAt = null;

    /** The last timestep spent, so a code cannot be replayed inside its own window. */
    #[ORM\Column(nullable: true)]
    private ?int $totpLastTimestep = null;

    /**
     * A new app's secret waiting beside the one in force, ciphertext as that one is: the account keeps its factor until
     * a code from the new app proves it was read, and only then does the new one take its place.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $totpReplacementSecret = null;

    /**
     * Whether its owner lets a passkey alone sign this account in. Off until they switch it on, and only beside the
     * authenticator app, which stays the way back; signing in this way still needs that, so this is a yes, not a key.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $passkeySignIn = false;

    /**
     * Rotated to force every session of this user out (admin-forced logout, password change): the security
     * token carries the stamp it was created with, and a mismatch on refresh means the token is stale.
     */
    #[ORM\Column(length: 32)]
    private string $securityStamp;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Email $email, string $displayName, string $locale, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7();
        $this->email = $email;
        $this->displayName = $displayName;
        $this->locale = $locale;
        $this->securityStamp = bin2hex(random_bytes(16));
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEmail(): Email
    {
        return $this->email;
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    /** The address it signs in with from now on; what ends with the old one is its caller's to end. */
    public function changeEmail(Email $email, \DateTimeImmutable $now): void
    {
        $this->email = $email;
        $this->touch($now);
    }

    /** The name its person goes by from now on: what is already written, a document or the journal, keeps the one it was written with. */
    public function rename(string $displayName, \DateTimeImmutable $now): void
    {
        if ($displayName === $this->displayName) {
            return;
        }
        $this->displayName = $displayName;
        $this->touch($now);
    }

    /** The language this account's mails and the API's own words are written in. */
    public function changeLocale(string $locale, \DateTimeImmutable $now): void
    {
        if ($locale === $this->locale) {
            return;
        }
        $this->locale = $locale;
        $this->touch($now);
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setActive(bool $active, \DateTimeImmutable $now): void
    {
        $this->isActive = $active;
        $this->touch($now);
    }

    public function isPlatformOperator(): bool
    {
        return $this->isPlatformOperator;
    }

    public function setPlatformOperator(bool $operator, \DateTimeImmutable $now): void
    {
        $this->isPlatformOperator = $operator;
        $this->touch($now);
    }

    public function getLastLoginAt(): ?\DateTimeImmutable
    {
        return $this->lastLoginAt;
    }

    public function getFailedLoginCount(): int
    {
        return $this->failedLoginCount;
    }

    public function getLockedUntil(): ?\DateTimeImmutable
    {
        return $this->lockedUntil;
    }

    /** Whether the password is locked: wrong passwords and six-digit codes lock it, a passkey and a recovery code pass. */
    public function isLockedAt(\DateTimeImmutable $now): bool
    {
        return null !== $this->lockedUntil && $this->lockedUntil > $now;
    }

    /**
     * A guess while the lock holds changes nothing: anyone could otherwise keep an owner locked out for good.
     *
     * @return bool whether this guess set the lock, which its owner is then told of once
     */
    public function recordFailedLogin(\DateTimeImmutable $now, int $lockAfter, \DateInterval $lockFor): bool
    {
        if ($this->isLockedAt($now)) {
            return false;
        }
        ++$this->failedLoginCount;
        $locks = $this->failedLoginCount >= $lockAfter;
        if ($locks) {
            $this->lockedUntil = $now->add($lockFor);
        }
        $this->touch($now);

        return $locks;
    }

    /** The lock lifted and the wrong guesses forgotten, as a password reset through the mailed link does. */
    public function unlock(\DateTimeImmutable $now): void
    {
        $this->failedLoginCount = 0;
        $this->lockedUntil = null;
        $this->touch($now);
    }

    /**
     * A sign-in on a locked password, by a passkey or a recovery code, leaves the lock and its count as they are: lifting
     * them would hand whoever is guessing the password a fresh budget each time its owner signs in.
     */
    public function recordSuccessfulLogin(\DateTimeImmutable $now): void
    {
        if (!$this->isLockedAt($now)) {
            $this->failedLoginCount = 0;
            $this->lockedUntil = null;
        }
        $this->lastLoginAt = $now;
        $this->touch($now);
    }

    /** The account closes at once: every session of it ends, and only signing in again before $finalAt opens it. */
    public function requestDeletion(\DateTimeImmutable $now, \DateTimeImmutable $finalAt): void
    {
        $this->deletionRequestedAt = $now;
        $this->deletionFinalAt = $finalAt;
        $this->securityStamp = bin2hex(random_bytes(16));
        $this->touch($now);
    }

    public function cancelDeletion(\DateTimeImmutable $now): void
    {
        $this->deletionRequestedAt = null;
        $this->deletionFinalAt = null;
        $this->touch($now);
    }

    public function isDeletionPending(): bool
    {
        return null !== $this->deletionRequestedAt;
    }

    /** Whether the moment told for its deletion has passed, $days after it was asked where none was kept. */
    public function isDeletionDue(\DateTimeImmutable $now, int $days): bool
    {
        $finalAt = $this->deletionFinalAt ?? $this->deletionRequestedAt?->modify(\sprintf('+%d days', $days));

        return null !== $finalAt && $finalAt < $now;
    }

    public function getDeletionRequestedAt(): ?\DateTimeImmutable
    {
        return $this->deletionRequestedAt;
    }

    /** The moment told for its deletion, null when none is asked. */
    public function getDeletionFinalAt(): ?\DateTimeImmutable
    {
        return $this->deletionFinalAt;
    }

    public function getPasswordHash(): string
    {
        return $this->passwordHash;
    }

    public function getPasswordChangedAt(): ?\DateTimeImmutable
    {
        return $this->passwordChangedAt;
    }

    /**
     * A new password: the hash is dated, and later policies (expiry, reuse) read that date. Every session opened
     * with the old one ends, which is what a password changed after a compromise is for.
     */
    public function setPasswordHash(string $hash, \DateTimeImmutable $now): void
    {
        $this->passwordHash = $hash;
        $this->passwordChangedAt = $now;
        $this->securityStamp = bin2hex(random_bytes(16));
        $this->touch($now);
    }

    /** The same password hashed with newer parameters: not a change the user made. */
    public function upgradePasswordHash(string $hash, \DateTimeImmutable $now): void
    {
        $this->passwordHash = $hash;
        $this->touch($now);
    }

    public function getSecurityStamp(): string
    {
        return $this->securityStamp;
    }

    /** Invalidates every existing session of this user on its next request. */
    public function rotateSecurityStamp(\DateTimeImmutable $now): void
    {
        $this->securityStamp = bin2hex(random_bytes(16));
        $this->touch($now);
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function touch(\DateTimeImmutable $now): void
    {
        $this->updatedAt = $now;
    }

    /**
     * Stores a freshly generated secret as pending, replacing an earlier pending one. Refused while an authenticator
     * is in force: starting over would switch it off, and a session is all it takes to start.
     */
    public function beginTotpEnrolment(string $cipherSecret, \DateTimeImmutable $now): void
    {
        if ($this->hasTotp()) {
            throw new \DomainException('An authenticator is already in force; it has to be removed before another is enrolled.');
        }

        $this->totpSecret = $cipherSecret;
        $this->totpConfirmedAt = null;
        $this->totpLastTimestep = null;
        $this->updatedAt = $now;
    }

    /**
     * The same secret sealed under another key, pending or in force as it was: rotating the key that seals it is not
     * a change the person made, so nothing else moves.
     */
    public function resealTotpSecret(string $cipherSecret): void
    {
        if (null === $this->totpSecret) {
            throw new \DomainException('There is no authenticator secret to reseal.');
        }

        $this->totpSecret = $cipherSecret;
    }

    /** Turns the pending secret into a real factor. The timestep is the one the confirming code came from, and is spent. */
    public function confirmTotpEnrolment(int $timestep, \DateTimeImmutable $now): void
    {
        if (null === $this->totpSecret) {
            throw new \DomainException('There is no pending enrolment to confirm.');
        }

        $this->totpConfirmedAt = $now;
        $this->totpLastTimestep = $timestep;
        $this->updatedAt = $now;
    }

    /**
     * Spends a timestep. Refuses anything not strictly newer than the last one, which is what stops a code
     * being replayed while it is still arithmetically valid.
     */
    public function useTotpTimestep(int $timestep, \DateTimeImmutable $now): void
    {
        if (!$this->hasTotp()) {
            throw new \DomainException('This account has no confirmed second factor.');
        }

        if (null !== $this->totpLastTimestep && $timestep <= $this->totpLastTimestep) {
            throw new \DomainException('That code has already been used.');
        }

        $this->totpLastTimestep = $timestep;
        $this->updatedAt = $now;
    }

    /**
     * Stores a new app's secret beside the one in force, replacing one still waiting. Nothing about signing in changes:
     * the app in force keeps working until confirmTotpReplacement.
     */
    public function beginTotpReplacement(string $cipherSecret, \DateTimeImmutable $now): void
    {
        if (!$this->hasTotp()) {
            throw new \DomainException('There is no authenticator in force to replace.');
        }

        $this->totpReplacementSecret = $cipherSecret;
        $this->updatedAt = $now;
    }

    /**
     * The new app takes the place of the old in one step, never leaving the account without one: the timestep is the
     * one the confirming code came from, spent as an enrolment's is.
     */
    public function confirmTotpReplacement(int $timestep, \DateTimeImmutable $now): void
    {
        if (!$this->hasTotp() || null === $this->totpReplacementSecret) {
            throw new \DomainException('There is no replacement waiting to confirm.');
        }

        $this->totpSecret = $this->totpReplacementSecret;
        $this->totpReplacementSecret = null;
        $this->totpConfirmedAt = $now;
        $this->totpLastTimestep = $timestep;
        $this->updatedAt = $now;
    }

    /** The waiting secret sealed under another key, as resealTotpSecret does for the one in force. */
    public function resealTotpReplacementSecret(string $cipherSecret): void
    {
        if (null === $this->totpReplacementSecret) {
            throw new \DomainException('There is no waiting authenticator secret to reseal.');
        }

        $this->totpReplacementSecret = $cipherSecret;
    }

    public function getTotpReplacementSecret(): ?string
    {
        return $this->totpReplacementSecret;
    }

    public function disableTotp(\DateTimeImmutable $now): void
    {
        $this->totpSecret = null;
        $this->totpReplacementSecret = null;
        $this->totpConfirmedAt = null;
        $this->totpLastTimestep = null;
        $this->updatedAt = $now;
    }

    public function hasTotp(): bool
    {
        return null !== $this->totpSecret && null !== $this->totpConfirmedAt;
    }

    public function signsInWithPasskey(): bool
    {
        return $this->passkeySignIn;
    }

    public function allowPasskeySignIn(bool $allowed, \DateTimeImmutable $now): void
    {
        $this->passkeySignIn = $allowed;
        $this->touch($now);
    }

    public function getTotpSecret(): ?string
    {
        return $this->totpSecret;
    }

    public function getTotpConfirmedAt(): ?\DateTimeImmutable
    {
        return $this->totpConfirmedAt;
    }

    public function getTotpLastTimestep(): ?int
    {
        return $this->totpLastTimestep;
    }
}
