<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * A document's line whose stock did not move is told without its own cause, so the sentence names each one it may be:
 * whoever is sent to check a unit that is right would never look at the lot that was missing.
 */
final class StockLeftOutTextsTest extends TestCase
{
    private const array UNIT = ['fr' => 'unité', 'en' => 'unit', 'ar' => 'وحدة'];
    private const array LOT = ['fr' => 'lot ', 'en' => 'lot ', 'ar' => 'دفعة'];
    private const array RETURN = ['fr' => 'retour', 'en' => 'return', 'ar' => 'رجع'];

    #[DataProvider('texts')]
    public function testItNamesEveryCauseALineMayHave(string $language, string $text, bool $sale, bool $return): void
    {
        self::assertStringContainsString(self::UNIT[$language], $text);
        if ($sale) {
            self::assertStringContainsString(self::LOT[$language], $text);
        }
        if ($return) {
            self::assertStringContainsString(self::RETURN[$language], $text);
        }
    }

    /** @return \Generator<string, array{string, string, bool, bool}> */
    public static function texts(): \Generator
    {
        $root = \dirname(__DIR__, 3);
        $told = [
            'stock_delivery_note_lines_left_out' => [true, false],
            'stock_invoice_lines_left_out' => [true, false],
            'stock_credit_lines_not_returned' => [false, true],
            'stock_document_lines_left_out' => [true, true],
        ];
        foreach (['fr', 'en', 'ar'] as $language) {
            $screen = self::texted(json_decode((string) file_get_contents("$root/web/public/i18n/$language.json"), true));
            $mail = self::texted(Yaml::parseFile("$root/api/translations/emails.$language.yaml"));
            $said = self::texted(json_decode((string) file_get_contents("$root/web/public/i18n/effects/$language.json"), true));
            foreach ($told as $name => [$sale, $return]) {
                yield "$language screen $name" => [$language, $screen[$name] ?? '', $sale, $return];
                yield "$language mail $name" => [$language, $mail[$name] ?? '', $sale, $return];
            }
            yield "$language toast left_out" => [$language, $said['left_out'] ?? '', true, false];
            yield "$language toast not_returned" => [$language, $said['not_returned'] ?? '', false, true];
        }
    }

    /**
     * Each text by the last part of its key, the longest where two share it: a notice has its title and its sentence.
     *
     * @return array<string, string>
     */
    private static function texted(mixed $texts): array
    {
        self::assertIsArray($texts);
        $by = [];
        array_walk_recursive($texts, static function (mixed $text, string|int $key) use (&$by): void {
            if (\is_string($text) && mb_strlen($text) > mb_strlen($by[$key] ?? '')) {
                $by[(string) $key] = $text;
            }
        });

        return $by;
    }
}
