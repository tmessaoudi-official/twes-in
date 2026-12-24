<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Tenancy\Domain\Model\Invitation;
use App\Tenancy\Domain\Repository\InvitationRepository;
use Symfony\Component\Uid\Uuid;

final class InMemoryInvitations implements InvitationRepository
{
    /** @var list<Invitation> */
    public array $invitations = [];

    public function ofId(Uuid $id): ?Invitation
    {
        foreach ($this->invitations as $invitation) {
            if ($invitation->getId()->equals($id)) {
                return $invitation;
            }
        }

        return null;
    }

    public function ofTokenHash(string $tokenHash): ?Invitation
    {
        foreach ($this->invitations as $invitation) {
            if (hash_equals($invitation->getTokenHash(), $tokenHash)) {
                return $invitation;
            }
        }

        return null;
    }

    public function pendingFor(Uuid $companyId, string $email): ?Invitation
    {
        foreach ($this->invitations as $invitation) {
            if ($invitation->getCompany()->getId()->equals($companyId)
                && $invitation->getEmail()->value === $email
                && null === $invitation->getAcceptedAt()) {
                return $invitation;
            }
        }

        return null;
    }

    public function lockedOfId(Uuid $id): ?Invitation
    {
        return $this->ofId($id);
    }

    public function lockedOfTokenHash(string $tokenHash): ?Invitation
    {
        return $this->ofTokenHash($tokenHash);
    }

    public function lockedPendingFor(Uuid $companyId, string $email): ?Invitation
    {
        return $this->pendingFor($companyId, $email);
    }

    public function openOfCompany(Uuid $companyId, \DateTimeImmutable $now): array
    {
        return array_values(array_filter(
            $this->invitations,
            static fn (Invitation $i) => $i->getCompany()->getId()->equals($companyId) && $i->isUsableAt($now),
        ));
    }

    public function unusedOfCompany(Uuid $companyId, \DateTimeImmutable $expiredSince): array
    {
        return array_values(array_filter(
            $this->invitations,
            static fn (Invitation $i) => $i->getCompany()->getId()->equals($companyId) && null === $i->getAcceptedAt() && $i->getExpiresAt() >= $expiredSince,
        ));
    }

    public function unusedOfCompanies(array $companyIds, \DateTimeImmutable $expiredSince): array
    {
        return array_values(array_filter(
            $this->invitations,
            static fn (Invitation $i) => array_any($companyIds, static fn (Uuid $id): bool => $i->getCompany()->getId()->equals($id)) && null === $i->getAcceptedAt() && $i->getExpiresAt() >= $expiredSince,
        ));
    }

    public function runOutUntold(\DateTimeImmutable $now, int $limit, int $past = 0): array
    {
        $runOut = array_values(array_filter(
            $this->invitations,
            static fn (Invitation $i): bool => null === $i->getAcceptedAt() && null === $i->getRunOutToldAt() && $i->getExpiresAt() < $now,
        ));
        usort($runOut, static fn (Invitation $a, Invitation $b): int => $a->getExpiresAt() <=> $b->getExpiresAt());

        return \array_slice($runOut, $past, $limit);
    }

    public function save(Invitation $invitation): void
    {
        if (!\in_array($invitation, $this->invitations, true)) {
            $this->invitations[] = $invitation;
        }
    }

    public function remove(Invitation $invitation): void
    {
        $this->invitations = array_values(array_filter($this->invitations, static fn (Invitation $i) => $i !== $invitation));
    }
}
