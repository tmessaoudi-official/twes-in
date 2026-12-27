<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Domain\Exception;

/**
 * « Annuler ce mouvement » refused, with the reason the screen words: a movement a person did not record, or that
 * corrects another (`not_reversible`), goods an order received (`receipt_undo`, from the order), a count (`count_again`),
 * a file's (`import_undo`), one taken back already (`reversed`), one a count stands on (`counted_since`), or one whose
 * goods are gone (`below_zero`). The last two name the goods and the place, which a receipt of several needs.
 */
final class StockMovementNotTakenBack extends \DomainException
{
    /** @param array<string, string> $params */
    public function __construct(public readonly string $reason, string $message, public readonly array $params = [])
    {
        parent::__construct($message);
    }
}
