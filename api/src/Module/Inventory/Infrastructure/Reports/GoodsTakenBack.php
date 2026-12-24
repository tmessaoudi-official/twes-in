<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Reports;

use App\Module\Inventory\Domain\Model\StockMovement;

/**
 * A movement recorded by mistake and taken back, by « Annuler ce mouvement » or with the import that wrote it: a report
 * reads it as never made. The bin may put an import back, and its movements then stand again.
 */
final class GoodsTakenBack
{
    /** In SQL, the id of the movement `$movement`, a row of stock_movement, takes back or puts back; null for any other. */
    public static function by(string $movement): string
    {
        return \sprintf(
            "COALESCE(%1\$s.reverses_movement_id, CASE WHEN %1\$s.source_type IN ('%2\$s', '%3\$s') THEN %1\$s.reverses_source_id END)",
            $movement, StockMovement::SOURCE_IMPORT_UNDO, StockMovement::SOURCE_IMPORT_REDO,
        );
    }

    /** The condition, in SQL, of a movement `$movement`, a row of stock_movement, taken back and not put back since. */
    public static function isTakenBack(string $movement): string
    {
        return \sprintf(
            "(EXISTS (SELECT 1 FROM stock_movement taking WHERE taking.reverses_movement_id = %1\$s.id)
              OR EXISTS (SELECT 1 FROM stock_movement undo
                          WHERE undo.reverses_source_id = %1\$s.id AND undo.source_type = '%2\$s'
                            AND NOT EXISTS (SELECT 1 FROM stock_movement redo WHERE redo.reverses_source_id = %1\$s.id AND redo.source_type = '%3\$s' AND redo.source_id = undo.source_id)))",
            $movement, StockMovement::SOURCE_IMPORT_UNDO, StockMovement::SOURCE_IMPORT_REDO,
        );
    }
}
