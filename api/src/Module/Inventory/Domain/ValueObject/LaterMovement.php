<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Domain\ValueObject;

/**
 * A valued movement after a receipt whose cost comes late, as `LateCost` reads it: a movement of its own, or one that
 * takes others back, exactly or in part.
 */
final readonly class LaterMovement
{
    /**
     * @param numeric-string      $quantity  signed
     * @param list<int>|null      $takesBack the places in the list of the movements it takes back, none when they were made before the receipt; null for a movement of its own
     * @param numeric-string|null $of        how much the movements it takes back moved in all, unsigned
     */
    private function __construct(public string $quantity, public ?array $takesBack, public ?string $of)
    {
    }

    /** @param numeric-string $quantity */
    public static function ofItsOwn(string $quantity): self
    {
        return new self($quantity, null, null);
    }

    /**
     * @param numeric-string $quantity
     * @param list<int>      $takesBack
     * @param numeric-string $of
     */
    public static function takingBack(string $quantity, array $takesBack, string $of): self
    {
        return new self($quantity, $takesBack, $of);
    }
}
