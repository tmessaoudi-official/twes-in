<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Shared\Domain\ValueObject\KeptWording;
use App\Texts\Application\PrintedWordings;
use Symfony\Component\Uid\Uuid;

/** Every company prints the labels the release ships, unless a test words some. */
final class InMemoryPrintedWordings implements PrintedWordings
{
    /** @param array<string, string> $labels */
    public function __construct(public array $labels = [])
    {
    }

    public function inForce(Uuid $companyId, string $language): KeptWording
    {
        return new KeptWording($this->labels);
    }
}
