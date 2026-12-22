<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\Returns;

/**
 * What a credit note's return came to. A piece received again by hand since its sale is left out, as it is in stock
 * already, and nothing is left to do about it; goods the sale never took out, a line that could not be read, or a piece
 * a line does not name while another of the sale is in stock already, are left out too and may still come back once that
 * is put right.
 */
final readonly class GoodsReturned
{
    /**
     * @param list<string> $leftOut why a line brought back nothing, or less than it said
     * @param bool         $settled everything the lines name is in stock again, brought back or received since
     */
    public function __construct(public array $leftOut, public bool $settled)
    {
    }
}
