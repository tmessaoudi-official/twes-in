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
 * A new sign-in address an account asked for, waiting for the code mailed to it: only whoever reads that mailbox can
 * finish the change. One per account, the last one asked; it ends when it is confirmed, taken back, past its time, after
 * a few wrong codes, or once the account signs in another way (its password changed), so a change someone else began does
 * not outlive the answer to it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'email_change')]
#[ORM\UniqueConstraint(name: 'uniq_email_change_user', columns: ['user_id'])]
class EmailChange
{
    /** Wrong codes a change may be given before it ends: a guess in 200,000 for one asked for. */
    public const int MOST_WRONG_CODES = 5;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(type: 'email', length: 254)]
    private Email $newEmail;

    /** The code's hash; null until the worker has made it, which it does for an address that already has an account too. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $codeHash = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $wrongCodes = 0;

    /** The account's stamp when this was asked: a password changed since gives it another, and ends the change. */
    #[ORM\Column(length: 32)]
    private string $securityStamp;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $expiresAt;

    public function __construct(User $user, Email $newEmail, \DateTimeImmutable $now, \DateInterval $validFor)
    {
        $this->id = Uuid::v7();
        $this->user = $user;
        $this->newEmail = $newEmail;
        $this->securityStamp = $user->getSecurityStamp();
        $this->createdAt = $now;
        $this->expiresAt = $now->add($validFor);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getNewEmail(): Email
    {
        return $this->newEmail;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getCodeHash(): ?string
    {
        return $this->codeHash;
    }

    public function sendCode(string $codeHash): void
    {
        $this->codeHash = $codeHash;
    }

    public function noteWrongCode(): void
    {
        ++$this->wrongCodes;
    }

    /** Up to and including the instant it expires. */
    public function isOpenAt(\DateTimeImmutable $now): bool
    {
        return $now <= $this->expiresAt
            && $this->wrongCodes < self::MOST_WRONG_CODES
            && $this->securityStamp === $this->user->getSecurityStamp();
    }
}
