<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Records;

use App\Module\Customers\Infrastructure\Records\CustomerMerges;
use App\Module\Inventory\Application\Merge\MergedStockHeld;
use App\Records\Application\RecordCatalogue;
use App\Records\Application\RecordMerge;
use App\Records\Application\RecordUse;
use App\Tests\Support\ShippedLanguages;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What a module declares deletable, the screens say in words: « Récemment supprimés » lists it, the journal says its
 * delete and its restore rather than the code the API recorded, and a refusal names each table that still uses it, as a
 * merge names each table that moves or stays: a table counted without its words showed its raw key in the merge dialog.
 * The declarations live in the API and the words in the web, so nothing on either side alone sees a pair left half
 * done; a subject added without its words reds here.
 */
final class RecordWordsTest extends KernelTestCase
{
    public function testEverySubjectIsListedAndSaidAndEveryUseIsNamed(): void
    {
        $catalogue = static::getContainer()->get(RecordCatalogue::class);
        $web = \dirname(__DIR__, 4).'/web';
        $deletes = self::read($web.'/src/app/shared/records/record-deletes.ts');
        $tables = self::read($web.'/src/app/shared/records/record-tables.ts');
        $journal = self::read($web.'/src/app/activity/activity-list.ts');
        $deletable = self::listed($deletes, 'export const DELETABLE_SUBJECTS = [');
        $named = self::listed($tables, 'export const NAMED_TABLES = [');
        $placedTables = self::listed($tables, 'export const PLACED_TABLES = [');
        $actions = self::listed($journal, 'export const ACTIVITY_ACTIONS: readonly string[] = [');
        $kinds = self::listed($journal, 'export const ACTIVITY_KINDS = [');
        $languages = ShippedLanguages::catalogue()->interface();
        $words = [];
        foreach ($languages as $language) {
            $texts = json_decode(self::read($web.'/public/i18n/records/'.$language.'.json'), true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($texts, $language);
            $words[$language] = $texts;
        }

        self::assertNotEmpty($catalogue->subjects());
        self::assertContains('record_removal.final', $actions);
        self::assertContains('record_removal', $kinds);
        foreach ($catalogue->subjects() as $table => $subject) {
            self::assertContains($table, $deletable, "$table is missing from DELETABLE_SUBJECTS");
            self::assertContains($table, $kinds, "$table is missing from ACTIVITY_KINDS");
            // A subject that is never merged journals no merge.
            foreach (null === $subject->mergedAway ? ['deleted', 'restored'] : ['deleted', 'restored', 'merged', 'merge_undone'] as $verb) {
                self::assertContains("$table.$verb", $actions, "$table.$verb is missing from ACTIVITY_ACTIONS");
            }
            foreach ($languages as $language) {
                self::assertIsString(self::at($words[$language], "records.recent.subjects.$table"), "records.recent.subjects.$table in $language");
            }
        }
        $counted = [];
        foreach ($catalogue->references() as $reference) {
            if (\in_array($reference->onDelete, [RecordUse::Uses, RecordUse::Cleared], true) || RecordMerge::Ignored !== $reference->onMerge) {
                $counted[$reference->table] = true;
            }
        }
        // Above what the vendors' and products' references alone count, so losing a module's declarations reds too.
        self::assertGreaterThanOrEqual(20, \count($counted));
        // A row only placed on a record that its restore found placed elsewhere is said by what it is.
        $placed = [];
        foreach ($catalogue->references() as $reference) {
            if (RecordUse::Placed === $reference->onDelete) {
                $placed[$reference->table] = true;
            }
        }
        self::assertNotEmpty($placed, 'a location drawn on a floor of the stock map');
        foreach (array_keys($placed) as $table) {
            self::assertContains($table, $placedTables, "$table is missing from PLACED_TABLES");
            foreach ($languages as $language) {
                self::assertIsString(self::at($words[$language], "records.placed_tables.$table"), "records.placed_tables.$table in $language");
            }
        }
        foreach (array_keys($counted) as $table) {
            self::assertContains($table, $named, "$table is missing from NAMED_TABLES");
            foreach ($languages as $language) {
                self::assertIsString(self::at($words[$language], "records.tables.$table"), "records.tables.$table in $language");
            }
        }
    }

    /**
     * What a merge's preview says a record carries beyond its rows is a kind the dialog words: each kind a module
     * previews has its sentence in every language and its case in the dialog, which otherwise says it only as « more ».
     */
    public function testEveryKindAMergePreviewCarriesIsWorded(): void
    {
        $web = \dirname(__DIR__, 4).'/web';
        $dialog = self::read($web.'/src/app/shared/records/record-merge-dialog.ts');
        $kinds = [...array_values(new \ReflectionClass(MergedStockHeld::class)->getConstants()), CustomerMerges::MAIN_CONTACTS];
        self::assertCount(4, $kinds, 'the stock carried, unseen, or waiting for a cost; a main contact in more than one customer');
        foreach (ShippedLanguages::catalogue()->interface() as $language) {
            $texts = json_decode(self::read($web.'/public/i18n/records/'.$language.'.json'), true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($texts, $language);
            self::assertIsString(self::at($texts, 'records.merge.carries.other'), "records.merge.carries.other in $language");
            foreach ($kinds as $kind) {
                self::assertIsString($kind);
                self::assertIsString(self::at($texts, "records.merge.carries.$kind"), "records.merge.carries.$kind in $language");
                self::assertStringContainsString("case '$kind':", $dialog, "the merge dialog words $kind");
            }
        }
    }

    private static function read(string $path): string
    {
        $content = file_get_contents($path);
        self::assertIsString($content, $path);

        return $content;
    }

    /** @return list<string> the quoted strings of the array literal opened by $opening */
    private static function listed(string $source, string $opening): array
    {
        $start = strpos($source, $opening);
        self::assertIsInt($start, $opening);
        $end = strpos($source, ']', $start + \strlen($opening));
        self::assertIsInt($end, $opening);
        preg_match_all("/'([a-z_.]+)'/", substr($source, $start, $end - $start), $matches);
        self::assertNotEmpty($matches[1], $opening);

        return $matches[1];
    }

    /** @param array<mixed> $tree */
    private static function at(array $tree, string $key): mixed
    {
        $node = $tree;
        foreach (explode('.', $key) as $part) {
            if (!\is_array($node) || !\array_key_exists($part, $node)) {
                return null;
            }
            $node = $node[$part];
        }

        return $node;
    }
}
