<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Infrastructure\Fiscal;

use App\Fiscal\Application\TaxUse\DeclaresTaxUses;
use App\Fiscal\Application\TaxUse\TaxUses;
use App\Fiscal\Infrastructure\TaxUse\TaxUseSql;
use App\Module\Quotes\Domain\ValueObject\QuoteStatus;
use App\Module\Quotes\Infrastructure\ApiPlatform\Security\QuotePermission;
use App\Module\Quotes\Infrastructure\Module\QuotesModule;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\Connection;

/**
 * A draft quote takes its line taxes anew when sent, so a change to a tax, or to a regime leaving one out, reaches every
 * draft carrying it; a sent quote keeps what it was sent with, and a quote carries no document tax.
 */
final readonly class QuoteTaxUses implements DeclaresTaxUses
{
    public const string DRAFT = 'quote.draft';

    public function __construct(private Connection $connection)
    {
    }

    public function key(): string
    {
        return 'quote';
    }

    public function module(): string
    {
        return QuotesModule::KEY;
    }

    public function permission(): string
    {
        return QuotePermission::READ;
    }

    public function kinds(): array
    {
        return [self::DRAFT];
    }

    public function holders(): array
    {
        return ['quote_line_tax.tax_component_id'];
    }

    public function count(string $kind, Company $company, TaxUses $uses): int
    {
        if (self::DRAFT !== $kind) {
            throw new \LogicException(\sprintf('Quotes count no %s.', $kind));
        }
        $params = ['company' => $company->getId()->toRfc4122(), 'draft' => QuoteStatus::Draft->value, ...TaxUseSql::parameters($uses)];
        $customer = '';
        if (null !== $uses->customerId) {
            $customer = ' AND q.customer_id = :customer';
            $params['customer'] = $uses->customerId->toRfc4122();
        }

        return Rows::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM quote q WHERE q.company_id = :company AND q.status = :draft'.$customer.'
               AND '.TaxUseSql::holds($uses, 'EXISTS (SELECT 1 FROM quote_line l JOIN quote_line_tax t ON t.line_id = l.id
                            WHERE l.quote_id = q.id AND '.TaxUseSql::reaches('t.tax_component_id').')'),
            $params,
        ));
    }
}
