<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Expenses\Domain;

use App\Module\Expenses\Domain\Exception\InvalidExpense;
use App\Module\Expenses\Domain\Model\ExpenseCategory;
use App\Tenancy\Domain\Model\Company;
use PHPUnit\Framework\TestCase;

final class ExpenseCategoryTest extends TestCase
{
    private Company $company;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-09-14 09:00:00');
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', $this->now);
    }

    /** Two moves at the same moment once put two of them under each other: nothing goes under them, and the walk ends. */
    public function testNothingGoesUnderCategoriesThatSitUnderEachOther(): void
    {
        $first = ExpenseCategory::create($this->company, 'Énergie', null, $this->now);
        $second = ExpenseCategory::create($this->company, 'Électricité', $first, $this->now);
        $third = ExpenseCategory::create($this->company, 'Groupe électrogène', null, $this->now);
        new \ReflectionProperty(ExpenseCategory::class, 'parent')->setValue($first, $second);

        try {
            $third->revise('Groupe électrogène', $first, true, $this->now);
            self::fail('A loop has no top to sit under.');
        } catch (InvalidExpense $refused) {
            self::assertSame('under_itself', $refused->reason);
        }
        $first->revise('Énergie', null, true, $this->now);
        self::assertNull($first->getParent(), 'the loop is opened by taking one of them out');
    }
}
