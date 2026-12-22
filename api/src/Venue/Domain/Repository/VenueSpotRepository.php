<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Venue\Domain\Repository;

use App\Venue\Domain\Model\VenueSpot;
use Symfony\Component\Uid\Uuid;

interface VenueSpotRepository
{
    /** Null for a spot that does not exist or belongs to another company. */
    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?VenueSpot;

    public function save(VenueSpot $spot): void;

    public function remove(VenueSpot $spot): void;
}
