<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The database compiles no query on the fly, in development, in the gates and in production alike: it decides on an
 * estimated cost, and spent a third of a second compiling the home page's VAT figure to read what takes two
 * milliseconds. Read from the compose files, as a postgres started before the setting keeps running without it.
 */
final class PostgresSettingsTest extends TestCase
{
    public function testNoComposeFileStartsPostgresWithoutTheSetting(): void
    {
        $files = glob(__DIR__.'/../../../compose*.yaml');
        self::assertNotFalse($files);
        $commands = [];
        foreach ($files as $file) {
            // `!reset` and `!override` are Compose's own tags.
            $compose = Yaml::parseFile($file, Yaml::PARSE_CUSTOM_TAGS);
            $postgres = \is_array($compose) && \is_array($compose['services'] ?? null) ? ($compose['services']['postgres'] ?? null) : null;
            if (\is_array($postgres) && \is_array($postgres['command'] ?? null)) {
                $commands[basename($file)] = implode(' ', array_filter($postgres['command'], \is_string(...)));
            }
        }

        self::assertArrayHasKey('compose.yaml', $commands);
        foreach ($commands as $file => $command) {
            self::assertStringContainsString('-c jit=off', $command, $file.' names a command of its own, which replaces the one before it whole');
        }
    }
}
