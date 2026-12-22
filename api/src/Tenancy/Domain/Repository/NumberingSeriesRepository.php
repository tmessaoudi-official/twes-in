<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Domain\Repository;

use App\Tenancy\Domain\Model\NumberingSeries;
use Symfony\Component\Uid\Uuid;

interface NumberingSeriesRepository
{
    /** @return list<NumberingSeries> one company's series, by establishment code, then document type */
    public function ofCompany(Uuid $companyId): array;

    /**
     * Every series of a company read fresh and locked until the current transaction ends, in one order for every caller:
     * what holds between two of them is then judged on both as they stand.
     *
     * @return list<NumberingSeries> by id
     */
    public function lockedOfCompany(Uuid $companyId): array;

    /** Null for a series that does not exist or belongs to another company. */
    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?NumberingSeries;

    /**
     * The default series an establishment numbers a document type from, read fresh and locked until the current
     * transaction ends, so a second one waits for it; null when the establishment numbers no such document.
     */
    public function lockedDefaultFor(Uuid $establishmentId, string $documentType): ?NumberingSeries;

    /** The same series read as it stands, unlocked: for saying which number comes next, never for taking it. */
    public function defaultFor(Uuid $establishmentId, string $documentType): ?NumberingSeries;

    public function save(NumberingSeries $series): void;
}
