<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Infrastructure;

use App\Identity\Application\Mfa\Passkey\PasskeyHost;
use App\Identity\Infrastructure\Passkey\WebauthnPasskeyCeremonies;
use PHPUnit\Framework\TestCase;

final class WebauthnPasskeyCeremoniesTest extends TestCase
{
    /** The browser stops asking for the passkey when the API stops waiting for it, however long the operator set. */
    public function testTheBrowserWaitsAsLongAsTheAnswerIsWaitedFor(): void
    {
        $host = $this->createStub(PasskeyHost::class);
        $host->method('current')->willReturn('localhost');
        $ceremonies = new WebauthnPasskeyCeremonies($host, 'twes-in', ['http://localhost:8090'], 'PT2M');

        self::assertSame(120_000, self::timeoutOf($ceremonies->creationOptions('handle', 'someone@twes.local', 'Someone', [])));
        self::assertSame(120_000, self::timeoutOf($ceremonies->requestOptions([])));
    }

    private static function timeoutOf(string $options): mixed
    {
        $options = json_decode($options, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($options);

        return $options['timeout'] ?? null;
    }
}
