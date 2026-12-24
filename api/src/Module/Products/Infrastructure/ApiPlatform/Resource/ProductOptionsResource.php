<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\Module\Products\Infrastructure\ApiPlatform\Output\ProductTaxOption;
use App\Module\Products\Infrastructure\ApiPlatform\Output\ProductUnitOption;
use App\Module\Products\Infrastructure\ApiPlatform\State\Provider\ProductOptionsProvider;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * What the product form offers, read with product.read alone: the company's currency and its scale, its active units
 * and its active taxes charged on a line. Someone who may manage products need not also read the company's fiscal
 * setup to fill the form.
 */
#[ApiResource(
    shortName: 'ProductOptions',
    operations: [
        new Get(
            uriTemplate: '/companies/{companyId}/product-options',
            provider: ProductOptionsProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
        ),
    ],
)]
final class ProductOptionsResource
{
    public const string READ = 'product_options:read';
    private const array TAXES = [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['id', 'code', 'name', 'family', 'isDefault'],
            'properties' => ['id' => ['type' => 'string'], 'code' => ['type' => 'string'], 'name' => ['type' => 'string'], 'family' => ['type' => 'string', 'enum' => ['vat', 'levy']], 'isDefault' => ['type' => 'boolean']],
        ],
    ];

    /** The company's currency, ISO 4217: prices are in it. */
    #[ApiProperty(identifier: false)]
    #[Groups([self::READ])]
    public string $currency = '';

    /** How many decimals the currency has: an amount is rounded to it, a unit price may carry four. */
    #[Groups([self::READ])]
    public int $currencyScale = 2;

    /** @var list<ProductUnitOption> */
    #[ApiProperty(schema: [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['id', 'code', 'name', 'decimals'],
            'properties' => ['id' => ['type' => 'string'], 'code' => ['type' => 'string'], 'name' => ['type' => 'string'], 'decimals' => ['type' => 'integer']],
        ],
    ])]
    #[Groups([self::READ])]
    public array $units = [];

    /** @var list<ProductTaxOption> */
    #[ApiProperty(schema: self::TAXES)]
    #[Groups([self::READ])]
    public array $taxes = [];

    /**
     * The line taxes switched off since, which a product may still hold: named, never offered to one that does not.
     *
     * @var list<ProductTaxOption>
     */
    #[ApiProperty(schema: self::TAXES)]
    #[Groups([self::READ])]
    public array $retiredTaxes = [];

    /** How many photos a product may have. */
    #[Groups([self::READ])]
    public int $photosPerProduct = 0;

    /** How large one photo may be, in bytes. */
    #[Groups([self::READ])]
    public int $photoMaxBytes = 0;

    /**
     * What « À vérifier » may say to this reader in this company, for a list to offer only those: the cost to a cost
     * reader, the count while stock is kept, the VAT where it is charged.
     *
     * @var list<string>
     */
    #[ApiProperty(schema: ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ProductResource::CHECK_REASONS]])]
    #[Groups([self::READ])]
    public array $checkReasons = [];
}
