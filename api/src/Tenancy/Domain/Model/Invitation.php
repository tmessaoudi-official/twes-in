<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Domain\Model;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Shared\Domain\Service\CompanyOwned;
use App\Tenancy\Domain\ValueObject\InvitationToken;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * An offer to join a company, made to an address whether or not it has an account. It is single use and it expires;
 * an unknown token, an expired one and one already used are the same non-answer to whoever presents it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'invitation')]
#[ORM\UniqueConstraint(name: 'uniq_invitation_token_hash', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_invitation_company', columns: ['company_id'])]
class Invitation implements CompanyOwned
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\Column(type: 'email', length: 254)]
    private Email $email;

    /**
     * The role it was sent for, held by identity: a rename follows it, and another role taken onto its old name does
     * not become it. Null once that role is deleted, and an invitation whose role is gone is refused at the link.
     */
    #[ORM\ManyToOne(targetEntity: Role::class)]
    #[ORM\JoinColumn(name: 'role_id', nullable: true, onDelete: 'SET NULL')]
    private ?Role $role;

    /** The role's name when the invitation was sent, said while the role itself is gone. */
    #[ORM\Column(length: 64)]
    private string $roleName;

    /** SHA-256 of the raw token, hex; the raw value is in the mail and nowhere else. */
    #[ORM\Column(length: 64)]
    private string $tokenHash;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'invited_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $invitedBy;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $acceptedAt = null;

    /**
     * When the worker gave up mailing it, after its retries; null while it was mailed or is being. Written by the worker's
     * failure listener (`InvitationMailFailed`), outside this entity: by then the handler's entity manager may be closed.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $mailFailedAt = null;

    /**
     * When whoever sent it was told it ran out unused; null until then, so they are told once, whichever run of the worker
     * comes first after it ran out.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $runOutToldAt = null;

    public function __construct(
        Company $company,
        Email $email,
        Role $role,
        InvitationToken $token,
        \DateTimeImmutable $now,
        \DateInterval $validFor,
        ?User $invitedBy,
    ) {
        $this->id = Uuid::v7();
        $this->company = $company;
        $this->email = $email;
        $this->role = $role;
        $this->roleName = $role->getName();
        $this->tokenHash = $token->hash();
        $this->invitedBy = $invitedBy;
        $this->createdAt = $now;
        $this->expiresAt = $now->add($validFor);
    }

    /** Usable up to and including the instant it expires. */
    public function isUsableAt(\DateTimeImmutable $now): bool
    {
        return null === $this->acceptedAt && $now <= $this->expiresAt;
    }

    /**
     * The link that is mailed, made when the mail is: the one the invitation was created with is never written out,
     * so a link exists only once the worker has sent it, and a second sending leaves only the newest link working.
     */
    public function renewToken(InvitationToken $token): void
    {
        $this->tokenHash = $token->hash();
        // A new sending is under way: a failure before it no longer stands, and the worker says so again if this one fails.
        $this->mailFailedAt = null;
    }

    /** @throws \DomainException when it was already used or has expired */
    public function accept(\DateTimeImmutable $now): void
    {
        if (!$this->isUsableAt($now)) {
            throw new \DomainException('That invitation can no longer be used.');
        }
        $this->acceptedAt = $now;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function getEmail(): Email
    {
        return $this->email;
    }

    public function getRole(): ?Role
    {
        return $this->role;
    }

    public function getRoleName(): string
    {
        return $this->role?->getName() ?? $this->roleName;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getInvitedBy(): ?User
    {
        return $this->invitedBy;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getAcceptedAt(): ?\DateTimeImmutable
    {
        return $this->acceptedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getMailFailedAt(): ?\DateTimeImmutable
    {
        return $this->mailFailedAt;
    }

    /** Its sender was told it ran out unused, or there was nobody left to tell: either way it is not asked again. */
    public function runOutTold(\DateTimeImmutable $now): void
    {
        $this->runOutToldAt = $now;
    }

    public function getRunOutToldAt(): ?\DateTimeImmutable
    {
        return $this->runOutToldAt;
    }
}
