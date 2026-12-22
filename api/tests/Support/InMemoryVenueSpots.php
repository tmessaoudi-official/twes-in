<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Venue\Domain\Model\VenueSpot;
use App\Venue\Domain\Repository\VenueSpotRepository;
use Symfony\Component\Uid\Uuid;

final class InMemoryVenueSpots implements VenueSpotRepository
{
    /** @var list<VenueSpot> */
    public array $spots = [];

    /** @return list<VenueSpot> what a test finds drawn on one area */
    public function ofArea(Uuid $areaId): array
    {
        return array_values(array_filter($this->spots, static fn (VenueSpot $s) => $s->getArea()->getId()->equals($areaId)));
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?VenueSpot
    {
        return array_find($this->spots, static fn (VenueSpot $s) => $s->getId()->equals($id) && $s->getCompany()->getId()->equals($companyId));
    }

    public function save(VenueSpot $spot): void
    {
        if (!\in_array($spot, $this->spots, true)) {
            $this->spots[] = $spot;
        }
    }

    public function remove(VenueSpot $spot): void
    {
        $this->spots = array_values(array_filter($this->spots, static fn (VenueSpot $s) => $s !== $spot));
    }
}
