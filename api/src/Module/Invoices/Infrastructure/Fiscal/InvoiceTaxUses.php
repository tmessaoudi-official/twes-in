<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Fiscal;

use App\Fiscal\Application\TaxUse\DeclaresTaxUses;
use App\Fiscal\Application\TaxUse\TaxUses;
use App\Fiscal\Infrastructure\TaxUse\TaxUseSql;
use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\InvoicePermission;
use App\Module\Invoices\Infrastructure\Module\InvoicesModule;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\Connection;

/**
 * A draft invoice takes its taxes anew when issued, on its lines and on the document, so a change to a tax, or to a
 * regime leaving one out, reaches every draft carrying it. A draft credit note is left out, and so is a line giving a
 * deposit back: they give back what an issued invoice charged, whatever the tax says since.
 */
final readonly class InvoiceTaxUses implements DeclaresTaxUses
{
    public const string DRAFT = 'invoice.draft';

    public function __construct(private Connection $connection)
    {
    }

    public function key(): string
    {
        return 'invoice';
    }

    public function module(): string
    {
        return InvoicesModule::KEY;
    }

    public function permission(): string
    {
        return InvoicePermission::READ;
    }

    public function kinds(): array
    {
        return [self::DRAFT];
    }

    public function holders(): array
    {
        return ['invoice_line_tax.tax_component_id', 'invoice_tax.tax_component_id'];
    }

    public function count(string $kind, Company $company, TaxUses $uses): int
    {
        if (self::DRAFT !== $kind) {
            throw new \LogicException(\sprintf('Invoices count no %s.', $kind));
        }
        $params = ['company' => $company->getId()->toRfc4122(), 'draft' => InvoiceStatus::Draft->value, 'invoice' => InvoiceType::Invoice->value, ...TaxUseSql::parameters($uses)];
        $customer = '';
        if (null !== $uses->customerId) {
            $customer = ' AND i.customer_id = :customer';
            $params['customer'] = $uses->customerId->toRfc4122();
        }

        return Rows::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM invoice i WHERE i.company_id = :company AND i.status = :draft AND i.document_type = :invoice'.$customer.'
               AND '.TaxUseSql::holds($uses, self::carries('i')),
            $params,
        ));
    }

    /** The invoice under the alias carries a tax reached, on a line it sells or on the document; its parameters are TaxUseSql's. */
    public static function carries(string $invoice): string
    {
        return '(EXISTS (SELECT 1 FROM invoice_line l JOIN invoice_line_tax t ON t.line_id = l.id
                          WHERE l.invoice_id = '.$invoice.'.id AND l.deducts_invoice_id IS NULL AND '.TaxUseSql::reaches('t.tax_component_id').')
                 OR EXISTS (SELECT 1 FROM invoice_tax d WHERE d.invoice_id = '.$invoice.'.id AND '.TaxUseSql::reaches('d.tax_component_id').'))';
    }
}
