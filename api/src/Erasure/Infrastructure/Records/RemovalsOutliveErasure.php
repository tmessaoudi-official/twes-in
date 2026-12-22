<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Erasure\Infrastructure\Records;

use App\Erasure\Domain\Repository\DataErasureRepository;
use App\Records\Application\Window\KeepsRemovalsUntil;
use App\Tenancy\Domain\Model\Company;

/** An erased quote names its customer, its lines their products: what is deleted while it may come back waits with it. */
final readonly class RemovalsOutliveErasure implements KeepsRemovalsUntil
{
    public function __construct(private DataErasureRepository $erasures)
    {
    }

    public function until(Company $company): ?\DateTimeImmutable
    {
        return $this->erasures->pendingOf($company->getId())?->getEffectiveAt();
    }
}
