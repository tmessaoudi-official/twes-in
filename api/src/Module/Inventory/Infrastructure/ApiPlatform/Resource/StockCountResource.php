<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use App\Module\Inventory\Domain\Model\StockLot;
use App\Module\Inventory\Infrastructure\ApiPlatform\State\Processor\RecordStockCountProcessor;
use App\Shared\Application\ListLimits;
use App\Shared\Infrastructure\Validation\Day;
use App\Shared\Infrastructure\Validation\ListLimit;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * What was found at several places, as an opening count is taken, written with stock.write: a count per place, all
 * stored or none, each part what was found there rather than a share of a total. A place may appear once; the same lot
 * applies to every part, as it does to one count. A refusal answers 422 naming the field. What one place counts alone
 * still goes through the stock movements.
 */
#[ApiResource(
    shortName: 'StockCount',
    operations: [
        new Post(
            uriTemplate: '/companies/{companyId}/stock-counts',
            processor: RecordStockCountProcessor::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
            denormalizationContext: ['groups' => [self::WRITE]],
            validationContext: ['groups' => [self::WRITE]],
        ),
    ],
)]
final class StockCountResource
{
    public const string READ = 'stock_count:read';
    public const string WRITE = 'stock_count:write';

    #[ApiProperty(identifier: false, writable: false)]
    #[Groups([self::READ])]
    public ?string $id = null;

    #[Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required'])]
    #[Assert\Uuid(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])]
    #[Groups([self::READ, self::WRITE])]
    public string $productId = '';

    /**
     * Where the product was counted and what was found there, in the order the person gave them.
     *
     * @var list<array{locationId: string, quantity: string}>
     */
    #[ApiProperty(schema: [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['locationId', 'quantity'],
            'properties' => ['locationId' => ['type' => 'string', 'format' => 'uuid'], 'quantity' => ['type' => 'string']],
        ],
    ])]
    #[Assert\Type('list', groups: [self::WRITE], payload: ['reason' => 'invalid_value'])]
    #[Assert\Count(min: 1, groups: [self::WRITE], payload: ['reason' => 'places_required'])]
    #[Assert\All([new Assert\Collection(
        fields: ['locationId' => [new Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required']), new Assert\Uuid(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])], 'quantity' => [new Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required']), new Assert\Type('string', groups: [self::WRITE], payload: ['reason' => 'invalid_value'])]],
        groups: [self::WRITE],
    )], groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    #[ListLimit(ListLimits::PRODUCT_PLACES, groups: [self::WRITE])]
    public array $parts = [];

    #[ApiProperty(schema: ['type' => ['string', 'null'], 'maxLength' => StockLot::CODE_MAX])]
    #[Groups([self::WRITE])]
    public ?string $lotCode = null;

    #[ApiProperty(schema: ['type' => ['string', 'null'], 'format' => 'date'])]
    #[Day(groups: [self::WRITE], payload: ['reason' => 'not_a_date'])]
    #[Groups([self::WRITE])]
    public ?string $lotExpiresOn = null;

    /**
     * The movements written, one per part and in the same order. Read only.
     *
     * @var list<string>
     */
    #[ApiProperty(writable: false, schema: ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'uuid']])]
    #[Groups([self::READ])]
    public array $movementIds = [];
}
