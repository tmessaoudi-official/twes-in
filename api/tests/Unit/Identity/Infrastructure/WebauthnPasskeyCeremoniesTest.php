<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Infrastructure;

use App\Identity\Application\Mfa\Passkey\PasskeyHost;
use App\Identity\Infrastructure\Passkey\WebauthnPasskeyCeremonies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebauthnPasskeyCeremoniesTest extends TestCase
{
    /** The browser stops asking for the passkey when the API stops waiting for it, however long the operator set. */
    public function testTheBrowserWaitsAsLongAsTheAnswerIsWaitedFor(): void
    {
        $ceremonies = $this->ceremonies();

        self::assertSame(120_000, self::timeoutOf($ceremonies->creationOptions('handle', 'someone@twes.local', 'Someone', [])));
        self::assertSame(120_000, self::timeoutOf($ceremonies->requestOptions([])));
    }

    /**
     * A passkey kept since an earlier release opens its account still, and what is kept of it afterwards is what that
     * release would have kept: an update put back reads it again. The keys, options and answers are recorded, each from
     * the release that wrote them: 5.3.9 kept no relying party id.
     *
     * @param array<string, string> $kept
     */
    #[DataProvider('storedPasskeys')]
    public function testAPasskeyKeptByAnEarlierReleaseStillSignsIn(array $kept): void
    {
        $updated = $this->ceremonies()->verifyAssertion($kept['requestOptions'], $kept['assertion'], $kept['record'], $kept['userHandle']);

        self::assertJsonStringEqualsJsonString($kept['recordAfter'], $updated);
    }

    /**
     * One whose making an earlier release began, its options asked before the update and answered after it.
     *
     * @param array<string, string> $kept
     */
    #[DataProvider('storedPasskeys')]
    public function testAPasskeyBegunOnAnEarlierReleaseIsStillMade(array $kept): void
    {
        $made = $this->ceremonies()->verifyRegistration($kept['creationOptions'], $kept['registration']);

        self::assertSame('localhost', $made->host);
        self::assertTrue($made->discoverable);
        $record = json_decode($made->record, true, 512, \JSON_THROW_ON_ERROR);
        $expected = json_decode($kept['record'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        self::assertIsArray($expected);
        foreach ($expected as $key => $value) {
            self::assertSame($value, $record[$key] ?? null, $key);
        }
    }

    /** The name sent is the address itself, as WebAuthn asks now that it deprecates a name of its own. */
    public function testANewPasskeyIsNamedAfterTheAddressItOpens(): void
    {
        $options = json_decode($this->ceremonies()->creationOptions('handle', 'someone@twes.local', 'Someone', []), true, 512, \JSON_THROW_ON_ERROR);

        self::assertIsArray($options);
        self::assertSame(['id' => 'localhost', 'name' => 'localhost'], $options['rp'] ?? null);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function storedPasskeys(): iterable
    {
        /** @var array<string, array<string, string>> $releases */
        $releases = json_decode((string) file_get_contents(__DIR__.'/stored-passkeys.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($releases as $version => $kept) {
            yield 'webauthn-lib '.$version => [$kept];
        }
    }

    private function ceremonies(): WebauthnPasskeyCeremonies
    {
        $host = $this->createStub(PasskeyHost::class);
        $host->method('current')->willReturn('localhost');
        $host->method('originsOf')->willReturn(['http://localhost:8090']);

        return new WebauthnPasskeyCeremonies($host, 'PT2M');
    }

    private static function timeoutOf(string $options): mixed
    {
        $options = json_decode($options, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($options);

        return $options['timeout'] ?? null;
    }
}
