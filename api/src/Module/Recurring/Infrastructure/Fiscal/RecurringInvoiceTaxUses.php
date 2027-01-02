<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Recurring\Infrastructure\Fiscal;

use App\Fiscal\Application\TaxUse\DeclaresTaxUses;
use App\Fiscal\Application\TaxUse\TaxUses;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\InvoicePermission;
use App\Module\Recurring\Application\RecurringModels;
use App\Module\Recurring\Infrastructure\Module\RecurringModule;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * A recurring invoice drafts each copy with its model's taxes taken anew, so a change to a tax, or to a regime leaving
 * one out, reaches every copy still to come. One that has drafted its last is done; a paused one is counted, as it drafts
 * again once resumed.
 */
final readonly class RecurringInvoiceTaxUses implements DeclaresTaxUses
{
    public const string MODEL = 'recurring_invoice.model';

    public function __construct(private Connection $connection, private RecurringModels $models)
    {
    }

    public function key(): string
    {
        return 'recurring_invoice';
    }

    public function module(): string
    {
        return RecurringModule::KEY;
    }

    public function permission(): string
    {
        return InvoicePermission::READ;
    }

    public function kinds(): array
    {
        return [self::MODEL];
    }

    public function holders(): array
    {
        return ['invoice_line_tax.tax_component_id', 'invoice_tax.tax_component_id'];
    }

    public function count(string $kind, Company $company, TaxUses $uses): int
    {
        if (self::MODEL !== $kind) {
            throw new \LogicException(\sprintf('Recurring invoices count no %s.', $kind));
        }
        $models = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT r.model_invoice_id FROM recurring_invoice r WHERE r.company_id = :company AND r.next_on IS NOT NULL ORDER BY r.id',
            ['company' => $company->getId()->toRfc4122()],
        ) as $row) {
            $models[] = Rows::text($row['model_invoice_id']);
        }
        if ([] === $models) {
            return 0;
        }
        $reached = array_flip($this->models->reaching(
            $company,
            array_values(\array_map(static fn (string $id): Uuid => Uuid::fromString($id), array_unique($models))),
            $uses,
        ));

        return \count(array_filter($models, static fn (string $id): bool => isset($reached[$id])));
    }
}
