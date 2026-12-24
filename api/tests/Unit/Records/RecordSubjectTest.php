<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Records;

use App\Records\Application\RecordSubject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecordSubjectTest extends TestCase
{
    public function testARecordIsNamedThroughTwoTablesWhenItHoldsNoWordOfItsOwn(): void
    {
        $subject = new RecordSubject('recurring_invoice', 'invoice.write', 'recurring', [], labelTable: 'invoice', labelKey: 'model_invoice_id', labelTableColumns: ['number'], labelNextTable: 'customer', labelNextKey: 'customer_id', labelNextColumns: ['name']);

        self::assertSame(['customer', 'customer_id', ['name']], [$subject->labelNextTable, $subject->labelNextKey, $subject->labelNextColumns]);
    }

    public function testAKindTakingAFurtherRightIsWithheldFromWhoeverLacksIt(): void
    {
        $subject = new RecordSubject('invoice', 'invoice.write', 'invoices', ['number'], kindColumn: 'document_type', kindRights: ['credit_note' => 'invoice.credit']);

        self::assertSame([], $subject->withheldKinds, 'nobody asked yet');
        self::assertSame(['credit_note'], $subject->forWhoever(static fn (string $right): bool => 'invoice.write' === $right)->withheldKinds);
        self::assertSame([], $subject->forWhoever(static fn (string $right): bool => 'invoice.credit' === $right)->withheldKinds);
    }

    /** @return iterable<string, array{callable(): RecordSubject}> */
    public static function badSubjects(): iterable
    {
        yield 'named by nothing' => [static fn (): RecordSubject => new RecordSubject('recurring_invoice', 'invoice.write', null, [])];
        yield 'a further step without a first' => [static fn (): RecordSubject => new RecordSubject('recurring_invoice', 'invoice.write', null, ['id'], labelNextTable: 'customer', labelNextKey: 'customer_id', labelNextColumns: ['name'])];
        yield 'a further step without its columns' => [static fn (): RecordSubject => new RecordSubject('recurring_invoice', 'invoice.write', null, [], labelTable: 'invoice', labelKey: 'model_invoice_id', labelTableColumns: ['number'], labelNextTable: 'customer', labelNextKey: 'customer_id')];
        yield 'a further step that is not a name' => [static fn (): RecordSubject => new RecordSubject('recurring_invoice', 'invoice.write', null, [], labelTable: 'invoice', labelKey: 'model_invoice_id', labelTableColumns: ['number'], labelNextTable: 'customer; drop', labelNextKey: 'customer_id', labelNextColumns: ['name'])];
        yield 'a kind with no column' => [static fn (): RecordSubject => new RecordSubject('invoice', 'invoice.write', null, ['number'], kindRights: ['credit_note' => 'invoice.credit'])];
        yield 'a kind column naming no kind' => [static fn (): RecordSubject => new RecordSubject('invoice', 'invoice.write', null, ['number'], kindColumn: 'document_type')];
    }

    /** @param callable(): RecordSubject $declare */
    #[DataProvider('badSubjects')]
    public function testASubjectThatCannotBeReadIsRefusedAtDeclaration(callable $declare): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $declare();
    }
}
