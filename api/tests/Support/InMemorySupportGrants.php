<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Tenancy\Domain\Model\SupportGrant;
use App\Tenancy\Domain\Repository\SupportGrantRepository;
use Symfony\Component\Uid\Uuid;

final class InMemorySupportGrants implements SupportGrantRepository
{
    /** @var array<string, SupportGrant> */
    private array $grants = [];

    public function liveIn(Uuid $companyId, \DateTimeImmutable $now): ?SupportGrant
    {
        return $this->allLiveIn($companyId, $now)[0] ?? null;
    }

    public function allLiveIn(Uuid $companyId, \DateTimeImmutable $now): array
    {
        $live = array_values(array_filter($this->grants, static fn (SupportGrant $grant): bool => $grant->getCompany()->getId()->equals($companyId) && $grant->isLiveAt($now)));
        usort($live, static fn (SupportGrant $a, SupportGrant $b): int => $b->getEndsAt() <=> $a->getEndsAt());

        return $live;
    }

    public function liveAt(\DateTimeImmutable $now, int $limit, Uuid $reader): array
    {
        return \array_slice(array_values(array_filter($this->grants, static fn (SupportGrant $grant): bool => $grant->isLiveAt($now) && $grant->opensTo($reader))), 0, $limit);
    }

    public function endedByTheInstallationUntold(): array
    {
        // The journal says it, which this double does not hold: TellEndedSupportGrantsTest reads the real one.
        return [];
    }

    public function lockedEndUntold(Uuid $id): ?SupportGrant
    {
        return null;
    }

    public function save(SupportGrant $grant): void
    {
        $this->grants[$grant->getId()->toRfc4122()] = $grant;
    }
}
