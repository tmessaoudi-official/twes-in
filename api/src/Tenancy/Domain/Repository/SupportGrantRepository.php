<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Domain\Repository;

use App\Tenancy\Domain\Model\SupportGrant;
use Symfony\Component\Uid\Uuid;

interface SupportGrantRepository
{
    /** The company's grant live at that moment, if any; granting ends the previous one, so there is at most one. */
    public function liveIn(Uuid $companyId, \DateTimeImmutable $now): ?SupportGrant;

    /**
     * Every grant of the company live at that moment, the one ending last first: what ending its access ends, asked with
     * the company's row held, so none opens beside them.
     *
     * @return list<SupportGrant>
     */
    public function allLiveIn(Uuid $companyId, \DateTimeImmutable $now): array;

    /**
     * Every grant live at that moment, across companies, that opens to that reader: those naming no operator and those
     * naming them. What an operator's switcher offers, the limit counted after that choice.
     *
     * @return list<SupportGrant>
     */
    public function liveAt(\DateTimeImmutable $now, int $limit, Uuid $reader): array;

    /**
     * The grants the installation ended, by the journal's own word, whose company is not told yet, in the order they were
     * made.
     *
     * @return list<Uuid>
     */
    public function endedByTheInstallationUntold(): array;

    /** That ended grant, its row held until the transaction this runs in ends; null once its company was told. */
    public function lockedEndUntold(Uuid $id): ?SupportGrant;

    public function save(SupportGrant $grant): void;
}
