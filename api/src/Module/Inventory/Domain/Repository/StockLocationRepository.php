<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Domain\Repository;

use App\Module\Inventory\Domain\Model\StockLocation;
use Symfony\Component\Uid\Uuid;

interface StockLocationRepository
{
    /** @return list<StockLocation> one company's locations, by code */
    public function ofCompany(Uuid $companyId): array;

    /** Null for a location that does not exist or belongs to another company. */
    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?StockLocation;

    /**
     * @param list<Uuid> $ids
     *
     * @return list<StockLocation> those of the company among these ids, in no particular order
     */
    public function ofIdsInCompany(array $ids, Uuid $companyId): array;

    public function defaultOf(Uuid $establishmentId): ?StockLocation;

    /**
     * Stores an establishment's main place and answers it, or the one another request started meanwhile: a page asks
     * for the places several times at once, and each finds none.
     */
    public function startDefault(StockLocation $default): StockLocation;

    public function ofCodeInEstablishment(string $code, Uuid $establishmentId): ?StockLocation;

    /**
     * The company's locations under one code. A code names one place per establishment, so this answers several only
     * when two establishments use the same one — which a file naming a code alone cannot tell apart.
     *
     * @return list<StockLocation>
     */
    public function ofCodeInCompany(string $code, Uuid $companyId): array;

    /**
     * Every location of the company that is drawn somewhere, by code, with its rectangle and that rectangle's floor
     * loaded. The binding is this side's, so the map's reader comes from here rather than from the venue, which knows
     * nothing about what a rectangle holds.
     *
     * @return list<StockLocation>
     */
    public function drawnInCompany(Uuid $companyId): array;

    /** How many locations sit directly under this one. */
    public function countChildren(Uuid $locationId): int;

    /** @return array<string, int> by location id, how many locations sit directly under each that holds any */
    public function childCounts(Uuid $companyId): array;

    /** No other request moves a location of the company under another until the transaction ends. */
    public function holdTree(Uuid $companyId): void;

    /** Reads this location and those above it again, once the tree is held, as another request may have moved one since. */
    public function readLineAgain(StockLocation $location): void;

    public function save(StockLocation $location): void;
}
