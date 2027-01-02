<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\RecurringExpenses\Infrastructure\Fiscal;

use App\Fiscal\Application\TaxUse\DeclaresTaxUses;
use App\Fiscal\Application\TaxUse\TaxUses;
use App\Module\Expenses\Infrastructure\ApiPlatform\Security\ExpensePermission;
use App\Module\RecurringExpenses\Application\RecurringExpenseModels;
use App\Module\RecurringExpenses\Infrastructure\Module\RecurringExpensesModule;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * A recurring expense drafts each copy with its model's taxes at the rates they have that day, so a change to a tax's
 * rate reaches every copy still to come. A regime is the sales' (an expense names no customer, and recording one refuses
 * no family), so a change asked by families or for a customer reaches none. One that has drafted its last is done; a
 * paused one is counted, as it drafts again once resumed.
 */
final readonly class RecurringExpenseTaxUses implements DeclaresTaxUses
{
    public const string MODEL = 'recurring_expense.model';

    public function __construct(private Connection $connection, private RecurringExpenseModels $models)
    {
    }

    public function key(): string
    {
        return 'recurring_expense';
    }

    public function module(): string
    {
        return RecurringExpensesModule::KEY;
    }

    public function permission(): string
    {
        return ExpensePermission::READ;
    }

    public function kinds(): array
    {
        return [self::MODEL];
    }

    public function holders(): array
    {
        return ['expense_line_tax.tax_component_id', 'expense_tax.tax_component_id'];
    }

    public function count(string $kind, Company $company, TaxUses $uses): int
    {
        if (self::MODEL !== $kind) {
            throw new \LogicException(\sprintf('Recurring expenses count no %s.', $kind));
        }
        if (null !== $uses->customerId || [] === $uses->components || $uses->lacking) {
            return 0;
        }
        $models = Rows::texts($this->connection->fetchFirstColumn(
            'SELECT r.model_expense_id FROM recurring_expense r WHERE r.company_id = :company AND r.next_on IS NOT NULL ORDER BY r.id',
            ['company' => $company->getId()->toRfc4122()],
        ));
        if ([] === $models) {
            return 0;
        }
        $carrying = array_flip($this->models->carrying(
            $company,
            array_values(\array_map(static fn (string $id): Uuid => Uuid::fromString($id), array_unique($models))),
            new TaxUses($uses->components),
        ));

        return \count(array_filter($models, static fn (string $id): bool => isset($carrying[$id])));
    }
}
