<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Demo\Application\DemoSettings;
use App\Settings\Application\CountrySettingDefaults;
use App\Settings\Application\SettingCatalog;
use App\Settings\Domain\ValueObject\SettingChain;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A default changed under a setting nobody chose changes what every installation that never chose does, at its next
 * update, with no one asking: it is a change of behaviour, and it is told. `setting-defaults.json` holds the defaults
 * the last release shipped: the catalogue's, the ones a shop's installation gives otherwise (APP_INSTALLATION=onprem,
 * read by `DemoSettings` alone), and each country's preset. Every default that differs from it, for a key the release
 * already had, is named in `docs/release-notes/next.md`; a key the release did not have is a new setting, today's
 * behaviour its default, and needs no line. At a release, the register is written again from what ships and the
 * notes' lines move under that release (the message below prints the register to write).
 */
final class SettingDefaultsChangedTest extends KernelTestCase
{
    private const string REGISTER = __DIR__.'/setting-defaults.json';
    private const string NOTES = __DIR__.'/../../../docs/release-notes/next.md';
    private const string PRESETS = __DIR__.'/../../config/fiscal';
    /** Where the notes name the keys; the lines above it explain, and may name a file. */
    private const string SECTION = '## Defaults changed';

    public function testEveryDefaultChangedSinceTheLastReleaseIsNamedInItsNotes(): void
    {
        $shipped = json_decode((string) file_get_contents(self::REGISTER), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($shipped);
        $current = self::current();
        $notes = (string) strstr((string) file_get_contents(self::NOTES), self::SECTION);
        $catalogue = $shipped['catalog'] ?? [];
        self::assertIsArray($catalogue);

        $unsaid = [];
        foreach ($current as $section => $defaults) {
            $before = $shipped[$section] ?? [];
            self::assertIsArray($before);
            foreach (array_unique([...array_keys($defaults), ...array_keys($before)]) as $key) {
                $had = 'catalog' === $section ? \array_key_exists($key, $before) : \array_key_exists($key, $catalogue);
                $changed = \array_key_exists($key, $defaults) !== \array_key_exists($key, $before)
                    || ($defaults[$key] ?? null) !== ($before[$key] ?? null);
                if ($had && $changed && !str_contains($notes, '`'.$key.'`')) {
                    $unsaid[] = \sprintf('%s: %s, %s -> %s', $section, $key, json_encode($before[$key] ?? null), json_encode($defaults[$key] ?? null));
                }
            }
        }

        self::assertSame([], $unsaid, "A default changed under people who never chose: name each key, in backquotes, in docs/release-notes/next.md, saying what it was and what it becomes.\nAt a release, write the register again:\n".json_encode($current, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
    }

    /** A key the notes name that changed nothing is a line saying what did not happen. */
    public function testTheNotesNameNoDefaultThatDidNotChange(): void
    {
        $shipped = json_decode((string) file_get_contents(self::REGISTER), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($shipped);
        $current = self::current();
        $notes = (string) file_get_contents(self::NOTES);
        $section = strstr($notes, self::SECTION);
        self::assertIsString($section, 'docs/release-notes/next.md keeps its « '.self::SECTION.' » section');
        preg_match_all('/`([a-z][a-z0-9_.-]*\.[a-z0-9_.-]+)`/', $section, $named);

        foreach (array_unique($named[1]) as $key) {
            $moved = false;
            foreach ($current as $section => $defaults) {
                $before = $shipped[$section] ?? [];
                self::assertIsArray($before);
                $moved = $moved || \array_key_exists($key, $defaults) !== \array_key_exists($key, $before)
                    || ($defaults[$key] ?? null) !== ($before[$key] ?? null);
            }
            self::assertTrue($moved, \sprintf('docs/release-notes/next.md names %s, whose default did not change since the last release.', $key));
        }
    }

    /** @return array<string, array<string, mixed>> by section, each by key, sorted */
    private static function current(): array
    {
        self::bootKernel();
        $catalog = static::getContainer()->get(SettingCatalog::class);
        $sections = ['catalog' => []];
        foreach (SettingChain::cases() as $chain) {
            foreach ($catalog->ofChain($chain) as $definition) {
                $sections['catalog'][$definition->key] = $definition->default;
            }
        }
        // The test container is a server's: what a shop's installation gives otherwise.
        $sections['onprem'] = [];
        foreach ((new DemoSettings(DemoSettings::SHOP))->settings() as $definition) {
            if ($definition->default !== ($sections['catalog'][$definition->key] ?? null)) {
                $sections['onprem'][$definition->key] = $definition->default;
            }
        }
        $countries = static::getContainer()->get(CountrySettingDefaults::class);
        $presets = glob(self::PRESETS.'/*.yaml');
        self::assertNotFalse($presets);
        self::assertNotSame([], $presets, 'the presets are read');
        foreach ($presets as $preset) {
            $country = basename($preset, '.yaml');
            $sections['country:'.$country] = $countries->of($country);
        }
        foreach ($sections as &$defaults) {
            ksort($defaults);
        }

        return $sections;
    }
}
