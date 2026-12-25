<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure;

use App\Shared\Infrastructure\Http\PhoneAddresses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhoneAddressesTest extends TestCase
{
    /** @return iterable<string, array{string, string|null}> */
    public static function addresses(): iterable
    {
        yield 'unset: the tab uses its own address' => ['', null];
        yield 'blank' => ['  ', null];
        yield 'an https origin' => ['https://192.168.1.20:8443', 'https://192.168.1.20:8443'];
        yield 'its trailing slash trimmed' => ['https://192.168.1.20:8443/', 'https://192.168.1.20:8443'];
        yield 'plain http, for a stack behind its own TLS' => ['http://phone.lan', 'http://phone.lan'];
        yield 'a path is not an origin' => ['https://192.168.1.20:8443/pair', null];
        yield 'not a URL' => ['192.168.1.20', null];
        yield 'another scheme' => ['javascript:alert(1)', null];
    }

    #[DataProvider('addresses')]
    public function testOnlyAnOriginIsAnAddress(string $configured, ?string $expected): void
    {
        self::assertSame($expected, (new PhoneAddresses($configured, ''))->onTheNetwork());
        self::assertSame($expected, (new PhoneAddresses('', $configured))->overTailscale());
    }

    public function testALabelIsPrintedWithTheNetworksAddressElseTheTailscaleOne(): void
    {
        self::assertSame('https://192.0.2.10', (new PhoneAddresses('https://192.0.2.10', 'https://shop-pc.tail1234.ts.net'))->printed());
        self::assertSame('https://shop-pc.tail1234.ts.net', (new PhoneAddresses('', 'https://shop-pc.tail1234.ts.net'))->printed());
        self::assertNull((new PhoneAddresses('', ''))->printed());
    }
}
