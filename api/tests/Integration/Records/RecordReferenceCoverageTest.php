<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Records;

use App\Records\Application\DeclaresRecordReferences;
use App\Records\Application\MergedAway;
use App\Records\Application\RecordCatalogue;
use App\Records\Application\RecordMerge;
use App\Records\Application\RecordReference;
use App\Records\Application\RecordSubject;
use App\Records\Infrastructure\RecordReferenceCoverage;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A record is « used » while a row names it, so every column that may name a subject's records must be declared, with
 * what a delete and a merge do about it: one forgotten, and a delete passes over a vendor a purchase order still names,
 * or a merge leaves that order naming the vendor that went.
 */
final class RecordReferenceCoverageTest extends KernelTestCase
{
    public function testEveryColumnNamingASubjectsRecordsIsDeclared(): void
    {
        self::assertSame([], RecordReferenceCoverage::unaccounted($this->connection(), $this->catalogue()));
    }

    /**
     * A record whose save takes its row before what it names is held before those by a merge too. One saved the other way
     * round, the record named held first, is listed here: a merge takes it after, as its save does.
     */
    public function testEveryRecordAMergeMovesSaysWhichIsHeldFirst(): void
    {
        $subjects = $this->catalogue()->subjects();
        $after = [];
        foreach ($this->catalogue()->references() as $reference) {
            $filed = null !== $reference->subject && null !== ($subjects[$reference->subject] ?? null)?->mergedAway && $reference->table !== $reference->subject && isset($subjects[$reference->table]);
            if ($filed && \in_array($reference->onMerge, [RecordMerge::Moves, RecordMerge::MovesOrDrops], true) && null === $reference->movesWhereColumn && !$reference->heldFirst) {
                $after[] = $reference->table.'.'.$reference->column;
            }
        }

        // A contact is written under its customer's lock; a price list's save takes no lock of its own.
        self::assertSame(['contact.customer_id', 'price_list.customer_id'], $after);
    }

    public function testTheVendorIsASubject(): void
    {
        self::assertArrayHasKey('vendor', $this->catalogue()->subjects());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function forgotten(): iterable
    {
        yield 'a foreign key named after the subject' => ['expense', 'vendor_id', 'expense.vendor_id names vendor records and is not declared'];
        yield 'a foreign key named otherwise' => ['product_barcode', 'supplier_id', 'product_barcode.supplier_id names vendor records and is not declared'];
        yield 'a column with no foreign key' => ['purchase_order', 'vendor_id', 'purchase_order.vendor_id names vendor records and is not declared'];
        yield 'a column naming rows of any table' => ['attachment', 'entity_id', 'attachment.entity_id may name vendor records and is not declared'];
        yield 'a text column naming rows of any table' => ['setting', 'level_id', 'setting.level_id may name vendor records and is not declared'];
        yield 'a foreign key into rows going with a record' => ['invoice_line_tax', 'line_id', 'invoice_line_tax.line_id names invoice_line rows, which go with a invoice, and nothing can declare it'];
        yield 'a column with no foreign key naming rows going with a record' => ['invoice_line', 'source_delivery_note_line_id', 'invoice_line.source_delivery_note_line_id names delivery_note_line rows, which go with a delivery_note, and is not declared as naming it through them'];
    }

    #[DataProvider('forgotten')]
    public function testAColumnLeftUndeclaredIsNamed(string $table, string $column, string $said): void
    {
        $without = $this->catalogueWithout(static fn (RecordReference $reference): bool => $table === $reference->table && $column === $reference->column);

        self::assertContains($said, RecordReferenceCoverage::unaccounted($this->connection(), $without));
    }

    /**
     * A merge drops the row the record kept already has a twin of; the twin is what the table's unique index says, or the
     * merge either drops a row it should have moved or moves one the index then refuses.
     */
    public function testTwinsSaidOtherwiseThanByAUniqueIndexAreNamed(): void
    {
        $vendorLinks = static fn (RecordReference $reference): bool => 'product_vendor' === $reference->table && 'product_id' === $reference->column;
        $twinsOff = new readonly class implements DeclaresRecordReferences {
            public function subjects(): array
            {
                return [];
            }

            public function references(): array
            {
                return [RecordReference::owned('product_vendor', 'product_id', 'product', RecordMerge::MovesOrDrops, 'Twins said wrong.')->droppingTwinsBy('vendor_code')];
            }
        };

        $unaccounted = RecordReferenceCoverage::unaccounted($this->connection(), new RecordCatalogue([...$this->catalogueWithout($vendorLinks)->declarations(), $twinsOff]));

        self::assertContains('product_vendor.product_id drops its twins by vendor_code, which no unique index of product_vendor holds with it', $unaccounted);
    }

    public function testADeclaredColumnThatNoLongerExistsIsNamed(): void
    {
        $gone = new readonly class implements DeclaresRecordReferences {
            public function subjects(): array
            {
                return [];
            }

            public function references(): array
            {
                return [RecordReference::uses('expense', 'old_vendor_id', 'vendor', RecordMerge::Stays, 'A column since dropped.')];
            }
        };

        self::assertContains('expense.old_vendor_id is declared and no longer exists', RecordReferenceCoverage::unaccounted($this->connection(), new RecordCatalogue([...$this->declarations(), $gone])));
    }

    public function testASubjectWithNoTableIsNamed(): void
    {
        $gone = new readonly class implements DeclaresRecordReferences {
            public function subjects(): array
            {
                return [new RecordSubject('old_supplier', 'vendor.write', null, ['name'])];
            }

            public function references(): array
            {
                return [];
            }
        };

        self::assertContains('the subject old_supplier has no table', RecordReferenceCoverage::unaccounted($this->connection(), new RecordCatalogue([...$this->declarations(), $gone])));
    }

    public function testASubjectMergedAsAnAliasWithoutItsColumnsIsNamed(): void
    {
        // An alias is switched off and points at the record kept: a table without both columns has nowhere to keep it.
        $aliased = new readonly class implements DeclaresRecordReferences {
            public function subjects(): array
            {
                return [new RecordSubject('role', 'company.roles', null, ['name'], MergedAway::Aliased)];
            }

            public function references(): array
            {
                return [];
            }
        };

        $unaccounted = RecordReferenceCoverage::unaccounted($this->connection(), new RecordCatalogue([...$this->declarations(), $aliased]));

        self::assertContains('the subject role is merged as an alias and role has no merged_into_id', $unaccounted);
        self::assertContains('the subject role is merged as an alias and role has no is_active', $unaccounted);
    }

    public function testARowNamingWhatGoesWithASubjectIsNamed(): void
    {
        // The engine copies and deletes an owned table's rows by the subject's ids; a row naming one of those rows would
        // be emptied, cascaded away uncopied, or refuse the delete, and nothing could declare it.
        $owning = new readonly class implements DeclaresRecordReferences {
            public function subjects(): array
            {
                return [new RecordSubject('role', 'company.roles', null, ['name'])];
            }

            public function references(): array
            {
                return [RecordReference::owned('invoice', 'customer_id', 'role', RecordMerge::Moves, 'Not so; a case.')];
            }
        };

        self::assertContains('invoice_line.invoice_id names invoice rows, which go with a role, and nothing can declare it', RecordReferenceCoverage::unaccounted($this->connection(), new RecordCatalogue([...$this->declarations(), $owning])));
    }

    public function testARecordNamedThroughRowsThatDoNotGoWithItIsNamed(): void
    {
        // The engine finds the rows to copy through the table named, by the subject's ids: rows of a table that does not
        // go with the record are found by nothing.
        $through = new readonly class implements DeclaresRecordReferences {
            public function subjects(): array
            {
                return [];
            }

            public function references(): array
            {
                return [RecordReference::owned('expense_line', 'vendor_id', 'vendor', RecordMerge::Ignored, 'Not so; a case.')->below('purchase_order', 'vendor_id')];
            }
        };

        self::assertContains('expense_line.vendor_id names the record through purchase_order, whose rows are not owned by it directly', RecordReferenceCoverage::unaccounted($this->connection(), new RecordCatalogue([...$this->declarations(), $through])));
    }

    /** @param callable(RecordReference): bool $drop */
    private function catalogueWithout(callable $drop): RecordCatalogue
    {
        $subjects = [];
        $references = [];
        foreach ($this->declarations() as $declaration) {
            $subjects = [...$subjects, ...$declaration->subjects()];
            foreach ($declaration->references() as $reference) {
                if (!$drop($reference)) {
                    $references[] = $reference;
                }
            }
        }

        return new RecordCatalogue([new readonly class($subjects, $references) implements DeclaresRecordReferences {
            /**
             * @param list<RecordSubject>   $subjects
             * @param list<RecordReference> $references
             */
            public function __construct(private array $subjects, private array $references)
            {
            }

            public function subjects(): array
            {
                return $this->subjects;
            }

            public function references(): array
            {
                return $this->references;
            }
        }]);
    }

    /** @return list<DeclaresRecordReferences> */
    private function declarations(): array
    {
        return $this->catalogue()->declarations();
    }

    private function catalogue(): RecordCatalogue
    {
        return static::getContainer()->get(RecordCatalogue::class);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
