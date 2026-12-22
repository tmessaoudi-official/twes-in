<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Import;

use App\ImportExport\Application\Undo\PutsBackImportRemovals;
use App\Module\Products\Application\ManageProducts;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * A vendor's code a file gave another vendor of its product goes back to the one that held it, before the links the file
 * added go: one made for that code is then free to go with them.
 */
final readonly class GiveBackMovedVendorCodes implements PutsBackImportRemovals
{
    public function __construct(private ManageProducts $manage)
    {
    }

    public function tables(): array
    {
        return [ProductVendorImport::MOVED];
    }

    public function beforeWhatWasAddedGoes(): bool
    {
        return true;
    }

    public function putBack(Company $company, array $removed, ?Uuid $actorUserId): array
    {
        // A code several rows moved goes from the last vendor it was given to the first that held it.
        $moves = [];
        foreach ($removed[ProductVendorImport::MOVED] ?? [] as $row) {
            $what = $row['what'];
            if (!\is_string($what['product'] ?? null) || !\is_string($what['code'] ?? null) || !\is_string($what['from'] ?? null) || !\is_string($what['number'] ?? null) || !\is_string($what['to'] ?? null)) {
                throw new \LogicException('A vendor\'s code moved by an import names its product, its code, who held it and who it was given to.');
            }
            $key = $what['product'].' '.$what['code'];
            $moves[$key] = [...$moves[$key] ?? ['product' => $what['product'], 'code' => $what['code'], 'from' => $what['from'], 'number' => $what['number']], 'to' => $what['to']];
        }

        $kept = [];
        foreach ($moves as $move) {
            array_push($kept, ...$this->manage->giveBackVendorCode($company, Uuid::fromString($move['product']), $move['code'], Uuid::fromString($move['from']), $move['number'], Uuid::fromString($move['to']), $actorUserId));
        }

        return $kept;
    }
}
