<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\Fiscal\Infrastructure\ApiPlatform\State\Provider\TaxUsesProvider;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * What a change reaches before it is saved (FC#32): the documents still to be issued, and the recurring ones still to be
 * drafted, that a change to a tax or to the company's VAT regime touches, one count per kind, each module switched on
 * answering for its own and each kind told only to who may read it. The screen says it in the change's consequence
 * dialog; nothing is written. A customer's regime is asked of the customers (`…/customers/{customerId}/tax-regimes/{code}/uses`).
 */
#[ApiResource(
    shortName: 'TaxUses',
    operations: [
        new Get(
            uriTemplate: '/companies/{companyId}/tax-components/{componentId}/uses',
            name: self::OF_TAX,
            provider: TaxUsesProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
            description: 'A tax of the company about to change: what carries it.',
        ),
        new Get(
            uriTemplate: '/companies/{companyId}/vat-regimes/{code}/uses',
            name: self::OF_VAT_REGIME,
            provider: TaxUsesProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
            description: 'The VAT regime the company is about to take: what carries a tax it leaves out (uses), and what carries none of a family it allows (lacking).',
        ),
    ],
)]
final class TaxUsesResource
{
    public const string READ = 'tax_uses:read';
    public const string OF_TAX = 'tax_component_uses';
    public const string OF_VAT_REGIME = 'vat_regime_uses';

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
