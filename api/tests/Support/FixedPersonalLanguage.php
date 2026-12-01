<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Identity\Application\Account\PersonalLanguage;
use Symfony\Component\Uid\Uuid;

/** The language a test says the person holds as their own, whoever asks; none until it says one. */
final class FixedPersonalLanguage implements PersonalLanguage
{
    public ?string $chosen = null;

    public function ownOf(Uuid $userId): ?string
    {
        return $this->chosen;
    }
}
