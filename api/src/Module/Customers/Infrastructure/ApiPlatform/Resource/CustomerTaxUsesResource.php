<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Customers\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\Module\Customers\Infrastructure\ApiPlatform\State\Provider\CustomerTaxUsesProvider;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * What a customer's regime becoming another reaches before it is saved (FC#32): that customer's documents still to be
 * issued, and the recurring invoices still to draft for them, that carry a tax the new regime leaves out, one count per
 * kind, as `…/tax-components/{componentId}/uses` says it of a tax. Nothing is written.
 */
#[ApiResource(
    shortName: 'CustomerTaxUses',
    operations: [
        new Get(
            uriTemplate: '/companies/{companyId}/customers/{customerId}/tax-regimes/{code}/uses',
            provider: CustomerTaxUsesProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
            description: 'The tax regime the customer is about to take: what of theirs carries a tax it leaves out (uses), and what carries none of a family it allows (lacking).',
        ),
    ],
)]
final class CustomerTaxUsesResource
{
    public const string READ = 'customer_tax_uses:read';

    /** @var list<array{kind: string, count: int}> each kind of document reached, with how many; none reached is left out */
    #[ApiProperty(identifier: false, schema: [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['kind', 'count'],
            'properties' => [
                'kind' => ['type' => 'string'],
                'count' => ['type' => 'integer'],
            ],
        ],
    ])]
    #[Groups([self::READ])]
    public array $uses = [];

    /**
     * @var list<array{kind: string, count: int}> for a regime, each kind of document carrying none of the families it
     *                                            allows that the one in force left out, issued as it stands unless changed
     */
    #[ApiProperty(identifier: false, schema: [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['kind', 'count'],
            'properties' => [
                'kind' => ['type' => 'string'],
                'count' => ['type' => 'integer'],
            ],
        ],
    ])]
    #[Groups([self::READ])]
    public array $lacking = [];

    /**
     * @param list<array{kind: string, count: int}> $uses
     * @param list<array{kind: string, count: int}> $lacking
     */
    public static function of(array $uses, array $lacking = []): self
    {
        $resource = new self();
        $resource->uses = $uses;
        $resource->lacking = $lacking;

        return $resource;
    }
}
