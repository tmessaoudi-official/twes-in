<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Reports;

use App\Module\Inventory\Domain\ValueObject\StockMovementKind;
use App\Shared\Infrastructure\Doctrine\KeptRecords;

/**
 * Whether what a delivery note took out came back when the note was cancelled: such goods were never sold and never
 * left, whatever counts sales or goods gone. A cancelled note puts them back under its own source, at the place and in
 * the lot they left; those of a product merged away since come back to the product kept, in its lot of the same code.
 */
final class CancelledNoteGoods
{
    /**
     * The condition, in SQL, of a movement out (`$out`, a row of stock_movement) whose goods a cancellation brought back,
     * `$product` being the product it names and `$lot` its lot, joined by the statement, the lot with a LEFT JOIN.
     */
    public static function broughtBack(string $out, string $product, string $lot): string
    {
        return \sprintf(
            "EXISTS (SELECT 1 FROM stock_movement back
                       JOIN product bp ON bp.id = back.product_id
                       LEFT JOIN stock_lot bl ON bl.id = back.lot_id
                      WHERE back.source_type = %1\$s.source_type AND back.source_id = %1\$s.source_id AND back.kind = '%2\$s'
                        AND %3\$s = %4\$s AND back.location_id = %1\$s.location_id AND bl.code IS NOT DISTINCT FROM %5\$s.code)",
            $out, StockMovementKind::In->value, KeptRecords::id('bp'), KeptRecords::id($product), $lot,
        );
    }
}
