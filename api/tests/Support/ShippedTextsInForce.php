<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Shared\Domain\ValueObject\KeptWording;
use App\Texts\Application\TextsInForce;
use Symfony\Component\Uid\Uuid;

/** No company reworded anything: what is written is written as it is. */
final class ShippedTextsInForce implements TextsInForce
{
    public function for(?Uuid $companyId, callable $write, ?KeptWording $kept = null): mixed
    {
        return $write();
    }
}
