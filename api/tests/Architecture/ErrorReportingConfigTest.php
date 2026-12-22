<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Shared\Infrastructure\ErrorReporting\ScrubPersonalData;
use Monolog\Level;
use PHPUnit\Framework\TestCase;
use Sentry\DataCollection\DataCollectionOptions;
use Sentry\Monolog\ExceptionToSentryIssueHandler;
use Sentry\Monolog\LogToSentryIssueHandler;
use Symfony\Component\Yaml\Yaml;

/**
 * What config/packages/sentry.yaml must keep for an error report to leave with nothing personal in it and for a tracker
 * that is down never to hold a request (docs/START.md § 15). The SDK loads in production only, so the file is read here.
 */
final class ErrorReportingConfigTest extends TestCase
{
    public function testAReportCarriesNoPersonAndPassesTheScrubber(): void
    {
        // Every kind the SDK collects on its own is named, for each one left out is collected by default.
        self::assertSame([
            'user_info' => false,
            'cookies' => ['mode' => 'off'],
            'http_headers' => ['request' => ['mode' => 'off'], 'response' => ['mode' => 'off']],
            'http_bodies' => [],
            'url_query_params' => ['mode' => 'off'],
            'gen_ai' => ['inputs' => false, 'outputs' => false],
            'database_query_data' => false,
            'queues' => false,
            'stack_frame_variables' => false,
            'frame_context_lines' => 5,
        ], self::setting('sentry', 'options', 'data_collection'));
        self::assertSame('never', self::setting('sentry', 'options', 'max_request_body_size'));
        self::assertSame(ScrubPersonalData::class, self::setting('sentry', 'options', 'before_send'));
    }

    public function testATrackerThatIsDownCostsSecondsAtMost(): void
    {
        self::assertLessThanOrEqual(1, self::setting('sentry', 'options', 'http_connect_timeout'));
        self::assertLessThanOrEqual(2, self::setting('sentry', 'options', 'http_timeout'));
    }

    /** Monolog is the one road in; the SDK's own listeners would report each error a second time. */
    public function testEachErrorIsReportedOnce(): void
    {
        self::assertFalse(self::setting('sentry', 'register_error_listener'));
        self::assertFalse(self::setting('sentry', 'register_error_handler'));
        self::assertFalse(self::setting('sentry', 'messenger', 'enabled'));
        self::assertSame(LogToSentryIssueHandler::class, self::setting('monolog', 'handlers', 'sentry', 'id'));
    }

    /** The first handler skips a record carrying an exception, so a second one must take it or no crash is ever reported. */
    public function testALoggedExceptionIsReportedAsWellAsALoggedMessage(): void
    {
        self::assertSame(['type' => 'service', 'id' => ExceptionToSentryIssueHandler::class], self::setting('monolog', 'handlers', 'sentry_exceptions'));
        foreach ([LogToSentryIssueHandler::class, ExceptionToSentryIssueHandler::class] as $handler) {
            self::assertSame(['$level' => Level::Error], self::setting('services', $handler, 'arguments'));
        }
    }

    /** A kind a later SDK learns to collect is collected by default: it must be named here before that release ships. */
    public function testNoKindOfDataTheSdkCollectsIsLeftToItsDefault(): void
    {
        $named = self::setting('sentry', 'options', 'data_collection');
        $kinds = new \ReflectionClassConstant(DataCollectionOptions::class, 'DEFAULTS')->getValue();
        self::assertIsArray($named);
        self::assertIsArray($kinds);

        self::assertSame([], array_diff(array_keys($kinds), array_keys($named)));
    }

    /** The value under the production section at that path, each level on the way an array. */
    private static function setting(string ...$path): mixed
    {
        $value = Yaml::parseFile(\dirname(__DIR__, 2).'/config/packages/sentry.yaml', Yaml::PARSE_CONSTANT);
        foreach (['when@prod', ...$path] as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }
}
