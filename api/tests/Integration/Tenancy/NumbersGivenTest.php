<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Tenancy;

use App\Module\DeliveryNotes\Infrastructure\Numbering\DeliveryNoteNumbersGiven;
use App\Module\Invoices\Infrastructure\Numbering\InvoiceNumbersGiven;
use App\Module\Purchases\Infrastructure\Numbering\PurchaseOrderNumbersGiven;
use App\Module\Quotes\Infrastructure\Numbering\QuoteNumbersGiven;
use App\Tenancy\Application\Numbering\NumbersGiven;
use App\Tenancy\Domain\ValueObject\NumberFormat;
use App\Tenancy\Infrastructure\Numbering\HighestSequence;
use App\Tests\Support\ShippedFiscalPresets;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/** What the documents say of the numbers a format would give again: read as the format prints them, no wider. */
final class NumbersGivenTest extends KernelTestCase
{
    public function testEveryDocumentAPresetNumbersIsAnsweredFor(): void
    {
        $answered = [];
        $printed = new NumberFormat('X-{SEQ}')->printedOn(new \DateTimeImmutable('2026-12-24'), '000');
        foreach ([InvoiceNumbersGiven::class, QuoteNumbersGiven::class, DeliveryNoteNumbersGiven::class, PurchaseOrderNumbersGiven::class] as $class) {
            $given = static::getContainer()->get($class);
            self::assertInstanceOf(NumbersGiven::class, $given);
            foreach ($given->documentTypes() as $type) {
                self::assertNull($given->highest(Uuid::v7(), $type, $printed), $type);
                $answered[] = $type;
            }
        }
        foreach (['TN', 'FR'] as $country) {
            self::assertEqualsCanonicalizing(array_keys(ShippedFiscalPresets::presets()->get($country)->numbering), $answered, $country);
        }
    }

    /** @return iterable<string, array{string, int|null}> */
    public static function formats(): iterable
    {
        yield 'as they were printed' => ['F-{YYYY}-{SEQ:4}', 12];
        yield 'wider than its padding' => ['G{YY}/{SEQ:2}/{EST}', 100];
        yield 'a month other than the day\'s' => ['F-{YYYY}-{MM}-{SEQ:4}', null];
        yield 'another padding never prints them' => ['F-{YYYY}-{SEQ:5}', null];
        yield 'nor a padding they are wider than with zeros' => ['F-{YYYY}-{SEQ}', null];
        yield 'another company\'s, another document\'s' => ['Z-{SEQ}', null];
        yield 'text in place of the sequence' => ['T-{SEQ}', null];
    }

    #[DataProvider('formats')]
    public function testTheHighestIsReadAsTheFormatPrintsIt(string $format, ?int $highest): void
    {
        $company = Uuid::v7();
        $row = static fn (string $number, string $type = 'invoice', ?Uuid $of = null): string => \sprintf("('%s'::uuid, '%s', '%s')", ($of ?? $company)->toRfc4122(), $type, $number);
        $documents = 'SELECT v.company_id, v.document_type, v.number FROM (VALUES '.implode(', ', [
            $row('F-2026-0003'), $row('F-2026-0012'), $row('F-2025-0040'), $row('F-2026-11-0050'), $row('G26/07/000'), $row('G26/100/000'), $row('G26/900/001'),
            $row('Z-9', 'quote'), $row('Z-8', of: Uuid::v7()), $row('T-A7'), $row('T-'),
        ]).') v(company_id, document_type, number)';

        self::assertSame($highest, static::getContainer()->get(HighestSequence::class)->of($documents, $company, 'invoice', new NumberFormat($format)->printedOn(new \DateTimeImmutable('2026-12-24'), '000')));
    }
}
