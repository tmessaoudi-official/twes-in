<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure;

use App\Identity\Application\Mfa\Passkey\PasskeyHost;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingCatalog;
use App\Settings\Application\SupportSettings;
use App\Shared\Infrastructure\Health\DatabaseProbe;
use App\Shared\Infrastructure\Health\HealthController;
use App\Tests\Support\InMemorySettings;
use PHPUnit\Framework\TestCase;

final class HealthControllerTest extends TestCase
{
    public function testAnUnreachableDatabaseYieldsServiceUnavailable(): void
    {
        $probe = new class implements DatabaseProbe {
            public function isReachable(): bool
            {
                return false;
            }
        };

        // No setting declared at all: reading one would throw, so the status page is not asked of a database that is down.
        $response = (new HealthController($probe, self::settings(), '2026.10.07.5', 'a7adf55f', 'prod', '', self::passkeysOn('twes.example.com', 'https://twes.example.com'), 0, 30, 'PT15M', 'P1D', 'PT90S', 'PT48H', 'PT2H', 8192, 200, 1000, 5242880, ['application/pdf'], 3))();

        self::assertSame(503, $response->getStatusCode());
        // Still says which build answers, where passkeys work and what the operator set for the page: the footer, the
        // sign-in page and every page's error reports and write keys read a degraded API too.
        self::assertSame(['status' => 'degraded', 'database' => 'unreachable', 'build' => ['version' => '2026.10.07.5', 'commit' => 'a7adf55f', 'mode' => 'prod'], 'deployment' => null, 'statusUrl' => null, 'passkeys' => ['host' => 'twes.example.com', 'address' => 'https://twes.example.com'], 'web' => ['errorReportsPerPage' => 0, 'errorReportBytes' => 8192, 'errorMessageLength' => 200, 'errorStackLength' => 1000, 'submissionRetryMinutes' => 30, 'passwordResetSeconds' => 900, 'signupSeconds' => 86400, 'stepUpSeconds' => 90, 'recordsUndoableSeconds' => 172800, 'erasureUndoableSeconds' => 7200, 'attachmentMaxBytes' => 5242880, 'attachmentTypes' => ['application/pdf'], 'attachmentsPerSubject' => 3]], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testAReachableDatabaseYieldsOk(): void
    {
        $probe = new class implements DatabaseProbe {
            public function isReachable(): bool
            {
                return true;
            }
        };

        $response = (new HealthController($probe, self::settings(new SupportSettings()), '2026.10.07.5', 'a7adf55f', 'prod', '', self::passkeysOn('localhost', null), 5, 15, 'PT1H', 'PT24H', 'PT5M', 'PT24H', 'PT24H', 16384, 500, 4000, 10485760, ['application/pdf', 'image/png'], 10))();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'ok', 'database' => 'ok', 'build' => ['version' => '2026.10.07.5', 'commit' => 'a7adf55f', 'mode' => 'prod'], 'deployment' => null, 'statusUrl' => null, 'passkeys' => ['host' => 'localhost', 'address' => null], 'web' => ['errorReportsPerPage' => 5, 'errorReportBytes' => 16384, 'errorMessageLength' => 500, 'errorStackLength' => 4000, 'submissionRetryMinutes' => 15, 'passwordResetSeconds' => 3600, 'signupSeconds' => 86400, 'stepUpSeconds' => 300, 'recordsUndoableSeconds' => 86400, 'erasureUndoableSeconds' => 86400, 'attachmentMaxBytes' => 10485760, 'attachmentTypes' => ['application/pdf', 'image/png'], 'attachmentsPerSubject' => 10]], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    /**
     * The operator may say only the release to anyone (app.health.public_build: version): no commit, mode or deployment,
     * and no « -dirty », while the footer still reads which release answers.
     */
    public function testAnInstallationSayingTheVersionOnlyKeepsTheRestToItself(): void
    {
        $probe = new class implements DatabaseProbe {
            public function isReachable(): bool
            {
                return true;
            }
        };

        $response = (new HealthController($probe, self::settings(new SupportSettings()), '2026.10.07.5-dirty', 'a7adf55f', 'dev', 'staging', self::passkeysOn('localhost', null), 5, 15, 'PT1H', 'PT24H', 'PT5M', 'PT24H', 'PT24H', 16384, 500, 4000, 10485760, ['application/pdf', 'image/png'], 10, 'version'))();

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame(['version' => '2026.10.07.5', 'commit' => null, 'mode' => null], $body['build']);
        self::assertNull($body['deployment']);
        self::assertSame('ok', $body['status']);
    }

    /** Where passkeys are bound now, as the installation's configuration or its operators' switch says. */
    private static function passkeysOn(string $host, ?string $address): PasskeyHost
    {
        return new readonly class($host, $address) implements PasskeyHost {
            public function __construct(private string $host, private ?string $address)
            {
            }

            public function current(): string
            {
                return $this->host;
            }

            public function address(): ?string
            {
                return $this->address;
            }

            public function madeHere(?string $host): bool
            {
                return ($host ?? $this->host) === $this->host;
            }

            public function installationName(): string
            {
                return $this->host;
            }
        };
    }

    private static function settings(SupportSettings ...$declared): ReadSetting
    {
        return new ReadSetting(new ResolveSettings(new SettingCatalog($declared), new InMemorySettings()));
    }
}
