<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Fiscal;

use App\Fiscal\Application\TaxUse\DeclaresTaxUses;
use App\Fiscal\Application\TaxUse\TaxUseCatalogue;
use App\Fiscal\Infrastructure\TaxUse\TaxUseCoverage;
use App\Module\DeliveryNotes\Infrastructure\Fiscal\DeliveryNoteTaxUses;
use App\Module\Invoices\Infrastructure\Fiscal\InvoiceTaxUses;
use App\Module\Quotes\Infrastructure\Fiscal\QuoteTaxUses;
use App\Module\Recurring\Infrastructure\Fiscal\RecurringInvoiceTaxUses;
use App\Module\RecurringExpenses\Infrastructure\Fiscal\RecurringExpenseTaxUses;
use App\ModuleRegistry\Application\ModuleStates;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every column naming a tax is read by what a tax change reaches, or excused with its reason: a new kind of document
 * carrying taxes that nobody counts would be issued at a rate no consequence dialog warned of.
 */
final class TaxUseCoverageTest extends KernelTestCase
{
    /** @var list<class-string<DeclaresTaxUses>> */
    private const array MEMBERS = [DeliveryNoteTaxUses::class, InvoiceTaxUses::class, QuoteTaxUses::class, RecurringInvoiceTaxUses::class, RecurringExpenseTaxUses::class];

    public function testEveryColumnNamingATaxIsReadOrExcused(): void
    {
        self::bootKernel();

        self::assertSame([], TaxUseCoverage::unaccounted($this->connection(), static::getContainer()->get(TaxUseCatalogue::class)));
    }

    /** @return iterable<string, array{class-string<DeclaresTaxUses>, string}> */
    public static function forgotten(): iterable
    {
        yield 'a line tax' => [DeliveryNoteTaxUses::class, 'delivery_note_line_tax.tax_component_id may name a tax and nothing says what a change of it reaches'];
        yield 'a document tax read by one member alone' => [RecurringExpenseTaxUses::class, 'expense_tax.tax_component_id may name a tax and nothing says what a change of it reaches'];
    }

    /** @param class-string<DeclaresTaxUses> $left */
    #[DataProvider('forgotten')]
    public function testAColumnNoMemberReadsIsNamed(string $left, string $said): void
    {
        self::bootKernel();
        $members = \array_map(self::member(...), array_values(array_filter(self::MEMBERS, static fn (string $class): bool => $class !== $left)));

        self::assertContains($said, TaxUseCoverage::unaccounted($this->connection(), new TaxUseCatalogue($members, static::getContainer()->get(ModuleStates::class))));
    }

    /** The members listed here are every member there is, or the forgotten cases would prove less than they say. */
    public function testTheMembersAreEveryDeclaration(): void
    {
        self::bootKernel();
        $keys = \array_map(static fn (string $class): string => self::member($class)->key(), self::MEMBERS);
        sort($keys);

        $declared = array_values(array_unique(array_merge(...array_values(static::getContainer()->get(TaxUseCatalogue::class)->holders()))));
        sort($declared);

        self::assertSame($keys, $declared);
    }

    /**
     * The consequence dialog says each kind counted in its words, in every language its texts are written in, and
     * words for no kind are stale: a kind added without them would be shown as its key (FC#32).
     */
    public function testEveryKindCountedIsWordedInEachLanguageOfTheDialog(): void
    {
        self::bootKernel();
        $kinds = array_merge(...\array_map(static fn (string $class): array => self::member($class)->kinds(), self::MEMBERS));
        sort($kinds);
        $texts = glob(\dirname(__DIR__, 4).'/web/public/i18n/change-reach/*.json') ?: [];
        self::assertGreaterThanOrEqual(3, \count($texts));

        foreach ($texts as $file) {
            $words = json_decode((string) file_get_contents($file), true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($words);
            $dialog = $words['change_reach'] ?? null;
            self::assertIsArray($dialog, $file);
            $byKind = $dialog['kinds'] ?? null;
            self::assertIsArray($byKind, $file);
            $worded = [];
            foreach ($byKind as $subject => $states) {
                self::assertIsArray($states, $file);
                foreach ($states as $state => $text) {
                    self::assertIsString($text, $file);
                    self::assertStringContainsString('count', $text, $file);
                    $worded[] = $subject.'.'.$state;
                }
            }
            sort($worded);

            self::assertSame($kinds, $worded, basename($file));
        }
    }

    /** @param class-string<DeclaresTaxUses> $class */
    private static function member(string $class): DeclaresTaxUses
    {
        $member = static::getContainer()->get($class);
        self::assertInstanceOf(DeclaresTaxUses::class, $member);

        return $member;
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
