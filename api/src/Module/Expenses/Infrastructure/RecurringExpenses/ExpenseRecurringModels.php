<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Infrastructure\RecurringExpenses;

use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Application\TaxUse\TaxUses;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Infrastructure\TaxUse\TaxUseSql;
use App\Module\Expenses\Application\ManageExpenses;
use App\Module\Expenses\Domain\Model\Expense;
use App\Module\RecurringExpenses\Application\RecurringExpenseModel;
use App\Module\RecurringExpenses\Application\RecurringExpenseModels;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * What a recurring expense shows of the expense it copies: what was bought, from whom, and what it came to. A vendor
 * merged away is named as the expense's own screens name it.
 */
final readonly class ExpenseRecurringModels implements RecurringExpenseModels
{
    public function __construct(private EntityManagerInterface $entityManager, private CurrencyScales $scales, private ManageExpenses $expenses)
    {
    }

    public function describe(Company $company, Uuid $expenseId): ?RecurringExpenseModel
    {
        return $this->describeAll($company, [$expenseId])[$expenseId->toRfc4122()] ?? null;
    }

    public function describeAll(Company $company, array $expenseIds): array
    {
        if ([] === $expenseIds) {
            return [];
        }
        $found = $this->entityManager->createQueryBuilder()
            ->select('e')->from(Expense::class, 'e')
            ->where('e.company = :company')->andWhere('e.id IN (:ids)')
            ->setParameter('company', $company->getId(), 'uuid')
            ->setParameter('ids', \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $expenseIds))
            ->getQuery()->getResult();
        $asRecorded = $this->expenses->namesVendorAsRecorded($company);
        $models = [];
        foreach (\is_array($found) ? $found : [] as $expense) {
            if (!$expense instanceof Expense) {
                continue;
            }
            $vendor = $asRecorded ? $expense->getVendor() : $expense->getVendor()?->standingFor();
            $models[$expense->getId()->toRfc4122()] = new RecurringExpenseModel(
                $expense->getDescription(),
                $vendor?->getProfile()->name ?? $expense->getPayee(),
                Decimal::format(Decimal::of($expense->getAmountGross()), $this->scales->of($expense->getCurrency())),
                $expense->getCurrency(),
            );
        }

        return $models;
    }

    public function carrying(Company $company, array $expenseIds, TaxUses $uses): array
    {
        if ([] === $expenseIds || $uses->isEmpty()) {
            return [];
        }

        return Rows::texts($this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT e.id FROM expense e WHERE e.company_id = :company AND e.id = ANY(CAST(:ids AS uuid[]))
               AND (EXISTS (SELECT 1 FROM expense_line l JOIN expense_line_tax t ON t.line_id = l.id
                             WHERE l.expense_id = e.id AND '.TaxUseSql::reaches('t.tax_component_id').')
                    OR EXISTS (SELECT 1 FROM expense_tax d WHERE d.expense_id = e.id AND '.TaxUseSql::reaches('d.tax_component_id').'))
             ORDER BY e.id',
            ['company' => $company->getId()->toRfc4122(), 'ids' => '{'.implode(',', \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $expenseIds)).'}', ...TaxUseSql::parameters($uses)],
        ));
    }
}
