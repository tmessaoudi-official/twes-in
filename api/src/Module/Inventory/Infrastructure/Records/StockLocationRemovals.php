<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Records;

use App\Records\Application\Merge\MergeChanges;
use App\Records\Application\RemovalEffects;
use App\Records\Application\RemovalRestored;
use App\Records\Domain\Model\RecordRemoval;
use App\Records\Domain\ValueObject\RemovalKind;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * A place deleted leaves the products kept there with their other places, the next of which is then the main one: a file
 * or a picker naming no place would otherwise find none. The ranks are noted under the removal. Put back, it finds the
 * rank it had among them again, unless a person has made another place the main one since.
 */
final readonly class StockLocationRemovals implements RemovalEffects, RemovalRestored
{
    private const string TABLE = 'stock_location';
    private const string HOME = 'product_home_location';
    private const string RANK = 'position';

    public function __construct(private ProductHomeOrder $order, private MergeChanges $changes)
    {
    }

    public function subject(): string
    {
        return self::TABLE;
    }

    public function removing(Uuid $companyId, Uuid $removalId, array $ids): void
    {
        foreach ($this->order->without($companyId, $ids) as [$homeId, $rank]) {
            $this->changes->rewriting($companyId, self::HOME, self::RANK, $homeId, (string) $rank);
            $this->changes->set($companyId, $removalId, self::HOME, self::RANK, [$homeId], (string) $rank);
        }
    }

    public function restored(Company $company, RecordRemoval $removal, ?Uuid $actorUserId): void
    {
        if (RemovalKind::Delete === $removal->getKind() && self::TABLE === $removal->getSubject()) {
            $handedTo = array_filter($this->changes->noted($company->getId(), $removal->getId(), self::HOME, self::RANK), static fn (array $change): bool => '0' === $change['to']);
            $this->order->takeBack($company->getId(), $removal->recordIds(), array_fill_keys(array_keys($handedTo), true));
        }
    }
}
