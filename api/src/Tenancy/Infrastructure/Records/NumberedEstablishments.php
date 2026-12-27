<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Records;

use App\Records\Application\RecordsInUse;
use App\Records\Application\RemovalEffects;
use App\Tenancy\Domain\Model\NumberingSeries;
use App\Tenancy\Domain\Repository\NumberingSeriesRepository;
use Symfony\Component\Uid\Uuid;

/**
 * An establishment one of whose series has numbered a document stays, though the document itself is gone (erased since):
 * its number carries the code somewhere outside, and an establishment opened later under that code would give it again.
 */
final readonly class NumberedEstablishments implements RemovalEffects
{
    public function __construct(private NumberingSeriesRepository $series)
    {
    }

    public function subject(): string
    {
        return 'establishment';
    }

    public function removing(Uuid $companyId, Uuid $removalId, array $ids): void
    {
        $held = $this->series->lockedOfCompany($companyId);
        $kept = [];
        foreach ($ids as $id) {
            $numbered = array_values(array_filter($held, static fn (NumberingSeries $series): bool => $series->isNumbered() && $series->getEstablishment()->getId()->equals($id)));
            if ([] !== $numbered) {
                $establishment = $numbered[0]->getEstablishment();
                $kept[] = ['id' => $id->toRfc4122(), 'label' => $establishment->getCode().' '.$establishment->getName(), 'uses' => [['table' => 'numbering_series', 'column' => 'establishment_id', 'count' => \count($numbered)]]];
            }
        }
        if ([] !== $kept) {
            throw new RecordsInUse($kept);
        }
    }
}
