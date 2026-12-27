<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Settings\Application\SettingCatalog;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Infrastructure\Documentation\ConfigurationTables;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** docs/CONFIGURATION.md says every setting and parameter as the code declares it: a new one arrives with its line. */
final class ConfigurationGuideTest extends KernelTestCase
{
    private const string GUIDE = __DIR__.'/../../../docs/CONFIGURATION.md';

    public function testTheGuidesTablesAreWhatTheCodeDeclares(): void
    {
        $guide = (string) file_get_contents(self::GUIDE);

        self::assertSame(self::tables()->writtenInto($guide), $guide, 'Run `make configuration`: a setting or a parameter changed.');
    }

    public function testEverySettingHasItsLineWithALabelAPersonReads(): void
    {
        $settings = self::tables()->parts()['settings'];
        $seen = 0;
        foreach (SettingChain::cases() as $chain) {
            foreach (self::getContainer()->get(SettingCatalog::class)->ofChain($chain) as $definition) {
                ++$seen;
                self::assertMatchesRegularExpression('/^\| [^|—][^|]* \| `'.preg_quote($definition->key, '/').'` \|/mu', $settings, $definition->key);
            }
        }
        self::assertGreaterThan(150, $seen);
    }

    public function testEveryParameterIsSaidWithItsValue(): void
    {
        $yaml = (string) file_get_contents(__DIR__.'/../../config/services.yaml');
        $block = explode("\nservices:", explode("\nparameters:\n", $yaml)[1])[0];
        preg_match_all('/^    (app\.[a-z0-9_.]+:.*)$/m', $block, $found);
        self::assertGreaterThan(100, \count($found[1]));
        $said = explode("\n", self::tables()->parts()['parameters']);
        self::assertSame([], array_values(array_diff($found[1], $said)));
    }

    public function testAGuideWithoutItsMarksIsRefused(): void
    {
        $this->expectExceptionMessage('generated: settings');
        self::tables()->writtenInto("# A guide\n");
    }

    private static function tables(): ConfigurationTables
    {
        return self::getContainer()->get(ConfigurationTables::class);
    }
}
