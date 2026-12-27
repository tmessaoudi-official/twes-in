<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Records;

use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Module\Inventory\Infrastructure\Module\InventoryModule;
use App\Records\Application\DeclaresRecordReferences;
use App\Records\Application\RecordMerge;
use App\Records\Application\RecordReference;
use App\Records\Application\RecordSubject;

/**
 * A floor of the stock map goes to « Récemment supprimés » with what is drawn on it, its rectangles and its walls, and
 * comes back drawn as it was, by whoever removes stock records. The locations drawn there stay where they are in the
 * stock: they are only taken off the plan, and put back on it where nothing was drawn for them since. Its plan image
 * stays named by the floor in the bin, and is let go with it. Floors are not merged.
 */
final readonly class StockFloorRecords implements DeclaresRecordReferences
{
    public function subjects(): array
    {
        return [new RecordSubject('venue_area', StockPermission::WRITE, InventoryModule::KEY, ['name'], removePermission: StockPermission::REMOVE)];
    }

    public function references(): array
    {
        return [
            RecordReference::owned('venue_spot', 'area_id', 'venue_area', RecordMerge::Ignored, 'A rectangle is drawn on its floor and goes with it.'),
            RecordReference::owned('venue_structure', 'area_id', 'venue_area', RecordMerge::Ignored, 'A wall or a door is drawn on its floor and goes with it.'),
            RecordReference::placed('stock_location', 'spot_id', 'venue_area', 'A location is only drawn on one of the floor\'s rectangles: taken off the plan with it, the location stays in the stock.')
                ->below('venue_spot', 'area_id'),
            RecordReference::uses('venue_area', 'establishment_id', 'establishment', RecordMerge::Ignored, 'A floor drawn is a drawing of the establishment: it is deleted first, by whoever drew it.'),
        ];
    }
}
