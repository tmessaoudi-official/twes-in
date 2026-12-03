<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Audit;

use App\Audit\Application\NamesOnly;
use PHPUnit\Framework\TestCase;

final class NamesOnlyTest extends TestCase
{
    public function testItFindsEveryHeldKeyAtAnyDepthAsTheKeysLeadingToIt(): void
    {
        $changes = [
            'email' => 'ahmed@example.tn',
            'fields' => ['email', 'phone'],
            'lines' => [['customer' => 'Ahmed Ben Salah', 'quantity' => '2.000'], ['quantity' => '1.000']],
            'company' => ['name' => 'Carthage Conseil', 'iban' => 'TN59…'],
            'reason' => 'bad_password',
        ];

        self::assertSame([['email'], ['lines', '0', 'customer'], ['company']], NamesOnly::heldAt($changes));
        self::assertSame(['email', 'lines.0.customer', 'company'], NamesOnly::found($changes), 'a word in a list of fields names the field, and a held key is not walked into');
        self::assertSame([], NamesOnly::heldAt(['fields' => ['email'], 'reason' => 'email']));
    }
}
