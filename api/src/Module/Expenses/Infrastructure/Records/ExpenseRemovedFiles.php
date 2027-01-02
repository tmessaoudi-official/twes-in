<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Infrastructure\Records;

use App\Module\Expenses\Application\ManageExpenses;
use App\Module\Expenses\Infrastructure\ApiPlatform\Security\ExpensePermission;
use App\Module\Expenses\Infrastructure\Module\ExpensesModule;
use App\Records\Application\RemovedFiles\DeclaresRemovedFiles;
use App\Records\Infrastructure\RemovedFiles\RemovedAttachments;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/** An expense's receipts taken off, named by its reference, or what it bought while it has none. */
final readonly class ExpenseRemovedFiles implements DeclaresRemovedFiles
{
    public function __construct(private RemovedAttachments $attachments, private Connection $connection)
    {
    }

    public function kind(): string
    {
        return 'expense_attachment';
    }

    public function permission(): string
    {
        return ExpensePermission::WRITE;
    }

    public function module(): string
    {
        return ExpensesModule::KEY;
    }

    public function restoreRoute(): string
    {
        return 'api_expense_attachment_restore';
    }

    public function stillUndoable(Company $company, \DateTimeImmutable $now, \DateInterval $window): array
    {
        return $this->attachments->stillUndoable($company, ManageExpenses::ENTITY_TYPE, $now, $window, $this->kind(), $this->restoreRoute(), 'expenseId', function (array $ids) use ($company): array {
            $labels = [];
            foreach ($this->connection->fetchAllAssociative(
                'SELECT id, COALESCE(reference, description) AS label FROM expense WHERE company_id = :company AND id IN (:ids)',
                ['company' => $company->getId()->toRfc4122(), 'ids' => \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids)],
                ['ids' => ArrayParameterType::STRING],
            ) as $row) {
                $labels[Rows::text($row['id'])] = Rows::textOrNull($row['label']);
            }

            return $labels;
        });
    }
}
