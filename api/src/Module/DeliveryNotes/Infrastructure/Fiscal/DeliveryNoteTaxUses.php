<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Infrastructure\Fiscal;

use App\Fiscal\Application\TaxUse\DeclaresTaxUses;
use App\Fiscal\Application\TaxUse\TaxUses;
use App\Fiscal\Infrastructure\TaxUse\TaxUseSql;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteStatus;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\Security\DeliveryNotePermission;
use App\Module\DeliveryNotes\Infrastructure\Module\DeliveryNotesModule;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\Connection;

/**
 * A draft note takes its line taxes anew when validated, so a change to a tax, or to a regime leaving one out, reaches
 * every draft carrying it, but one handing over an issued invoice's goods, which keeps the taxes that invoice charged; a
 * validated note keeps what it was validated with, and a note carries no document tax.
 */
final readonly class DeliveryNoteTaxUses implements DeclaresTaxUses
{
    public const string DRAFT = 'delivery_note.draft';

    public function __construct(private Connection $connection)
    {
    }

    public function key(): string
    {
        return 'delivery_note';
    }

    public function module(): string
    {
        return DeliveryNotesModule::KEY;
    }

    public function permission(): string
    {
        return DeliveryNotePermission::READ;
    }

    public function kinds(): array
    {
        return [self::DRAFT];
    }

    public function holders(): array
    {
        return ['delivery_note_line_tax.tax_component_id'];
    }

    public function count(string $kind, Company $company, TaxUses $uses): int
    {
        if (self::DRAFT !== $kind) {
            throw new \LogicException(\sprintf('Delivery notes count no %s.', $kind));
        }
        $params = ['company' => $company->getId()->toRfc4122(), 'draft' => DeliveryNoteStatus::Draft->value, ...TaxUseSql::parameters($uses)];
        $customer = '';
        if (null !== $uses->customerId) {
            $customer = ' AND dn.customer_id = :customer';
            $params['customer'] = $uses->customerId->toRfc4122();
        }

        // A note of an issued invoice carries its lines alone, so one of them says it for the note.
        $billed = ' AND NOT EXISTS (SELECT 1 FROM delivery_note_line i WHERE i.delivery_note_id = dn.id AND i.source_invoice_line_id IS NOT NULL)';

        return Rows::int($this->connection->fetchOne(
            'SELECT COUNT(*) FROM delivery_note dn WHERE dn.company_id = :company AND dn.status = :draft'.$customer.$billed.'
               AND '.TaxUseSql::holds($uses, 'EXISTS (SELECT 1 FROM delivery_note_line l JOIN delivery_note_line_tax t ON t.line_id = l.id
                            WHERE l.delivery_note_id = dn.id AND '.TaxUseSql::reaches('t.tax_component_id').')'),
            $params,
        ));
    }
}
