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
 * An `app.*` parameter is what an operator changes to change the application: one that nothing reads takes the change
 * and does nothing with it. Each is named, whole, by the code or by another line of the configuration.
 */
final class ParametersReadTest extends TestCase
{
    /** Read by a test alone, by design: with the locked labels it classes every printed one (ShippedTextsTest). */
    private const array READ_BY_A_TEST = ['app.texts.open'];

    public function testEveryParameterIsReadSomewhere(): void
    {
        $api = \dirname(__DIR__, 2);
        $services = Yaml::parseFile($api.'/config/services.yaml', Yaml::PARSE_CUSTOM_TAGS | Yaml::PARSE_CONSTANT);
        self::assertIsArray($services);
        self::assertIsArray($services['parameters'] ?? null);
        $parameters = array_filter(\array_map(\strval(...), array_keys($services['parameters'])), static fn (string $name): bool => str_starts_with($name, 'app.'));
        self::assertGreaterThan(100, \count($parameters), 'the parameters are read, so an empty set cannot pass');

        $read = '';
        foreach (['src', 'config', 'templates'] as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($api.'/'.$folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && \in_array($file->getExtension(), ['php', 'yaml', 'twig'], true)) {
                    $source = (string) file_get_contents($file->getPathname());
                    // A parameter's own line, « app.x: value », declares it and reads nothing of it; a comment neither.
                    $read .= 'yaml' === $file->getExtension() ? preg_replace(['/^\s*#.*$/m', '/^\s*app\.[\w.]+:/m'], '', $source) : $source;
                }
            }
        }

        $unread = array_values(array_filter($parameters, static fn (string $name): bool => 1 !== preg_match('/'.preg_quote($name, '/').'(?![\w.])/', $read)));
        self::assertSame(self::READ_BY_A_TEST, $unread, 'nothing reads these parameters: delete each, or have what it sets read it');
    }
}
