<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Domain\Repository;

use App\Module\Expenses\Domain\Model\ExpenseCategory;
use Symfony\Component\Uid\Uuid;

interface ExpenseCategoryRepository
{
    /** @return list<ExpenseCategory> one company's categories, by name */
    public function ofCompany(Uuid $companyId): array;

    /** Null for a category that does not exist or belongs to another company. */
    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?ExpenseCategory;

    public function ofNameInCompany(string $name, Uuid $companyId): ?ExpenseCategory;

    /** No other request moves a category of the company under another until the transaction ends. */
    public function holdTree(Uuid $companyId): void;

    /** Reads this category and those above it again, once the tree is held, as another request may have moved one since. */
    public function readLineAgain(ExpenseCategory $category): void;

    public function save(ExpenseCategory $category): void;
}
