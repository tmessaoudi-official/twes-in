<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Translations;

use App\Tests\Support\ShippedLanguages;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * A setting that quotes a button, a status or a stamp quotes the words the reader will meet: a setting reworded beside
 * them, or translated on its own, sends them looking for a word no screen and no document holds.
 */
final class SettingsQuoteWhatIsShownTest extends TestCase
{
    private const string SCREENS = __DIR__.'/../../../../web/public/i18n';
    private const string PRINTED = __DIR__.'/../../../translations';

    /** What a setting quotes that is no word of the app: a law's own terms, and a status declined in its sentence. */
    private const array QUOTED_FROM_ELSEWHERE = [
        'settings.document.late_payment_rate_hint',
        'settings.document.exemption_reference_hint',
        'ar:settings.expense.late_grace_days_hint',
    ];

    public function testEveryWordASettingQuotesIsShownSomewhere(): void
    {
        $quoted = 0;
        $unknown = [];
        foreach (ShippedLanguages::catalogue()->interface() as $language) {
            $shown = [];
            foreach ([self::SCREENS."/$language.json", ...glob(self::SCREENS."/*/$language.json") ?: []] as $path) {
                foreach (self::texts(json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR)) as $text) {
                    $shown[self::plain($text)] = true;
                }
            }
            $printed = '';
            foreach (glob(self::PRINTED."/*.$language.yaml") ?: [] as $path) {
                $printed .= "\n".implode("\n", \array_map(self::plain(...), self::texts(Yaml::parseFile($path))));
            }
            foreach (self::texts(json_decode((string) file_get_contents(self::SCREENS."/settings/$language.json"), true, flags: \JSON_THROW_ON_ERROR)) as $key => $text) {
                if ([] !== array_intersect([$key, "$language:$key"], self::QUOTED_FROM_ELSEWHERE)) {
                    continue;
                }
                preg_match_all('/[«“]([^»”]+)[»”]/u', $text, $matches);
                foreach (array_merge(...\array_map(static fn (string $words): array => explode('›', $words), $matches[1])) as $words) {
                    // A quote cut short (« Vous économisez… ») is the start of a sentence, not a label to look for.
                    if (str_contains($words, '…')) {
                        continue;
                    }
                    ++$quoted;
                    if (!isset($shown[self::plain($words)]) && !str_contains($printed, self::plain($words))) {
                        $unknown[] = "$language $key: ".trim($words);
                    }
                }
            }
        }

        self::assertSame([], $unknown);
        self::assertGreaterThan(200, $quoted);
    }

    /** @return array<string, string> each text by its key */
    private static function texts(mixed $node, string $prefix = ''): array
    {
        if (\is_string($node)) {
            return [$prefix => $node];
        }
        $texts = [];
        foreach (\is_array($node) ? $node : [] as $key => $child) {
            $texts += self::texts($child, '' === $prefix ? (string) $key : "$prefix.$key");
        }

        return $texts;
    }

    /** As a reader takes it: no difference of capitals or of the kind of space. */
    private static function plain(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }
}
