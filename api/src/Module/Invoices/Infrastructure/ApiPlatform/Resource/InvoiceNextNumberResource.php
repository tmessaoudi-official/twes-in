<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\Module\Invoices\Infrastructure\ApiPlatform\State\Provider\InvoiceNextNumberProvider;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The number a draft would carry if it were issued now, which the question before issuing says (docs/SPEC.md § 7,
 * 2026-09-26 23:04). Nothing is taken: 409 when the document is no longer a draft or its establishment cannot number
 * it today.
 */
#[ApiResource(
    shortName: 'InvoiceNextNumber',
    operations: [
        new Get(
            uriTemplate: '/companies/{companyId}/invoices/{invoiceId}/next-number',
            provider: InvoiceNextNumberProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
        ),
    ],
)]
final class InvoiceNextNumberResource
{
    public const string READ = 'invoice_next_number:read';

    #[ApiProperty(identifier: false, required: true)]
    #[Groups([self::READ])]
    public string $number = '';

    /**
     * What issuing would state the operations are (goods, services or both), where the law asks; null where it asks
     * none, or when nothing says yet and issuing will ask.
     */
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'enum' => ['goods', 'services', 'both', null]])]
    #[Groups([self::READ])]
    public ?string $operationCategory = null;

    /**
     * The taxes at 0 % VAT the draft carries whose exemption mention is not written, by name, where the law asks the
     * invoice for it: said before issuing, which never refuses it. Empty where the law asks none.
     *
     * @var list<string>
     */
    #[ApiProperty(required: true, schema: ['type' => 'array', 'items' => ['type' => 'string']])]
    #[Groups([self::READ])]
    public array $taxesWithoutExemption = [];
}
