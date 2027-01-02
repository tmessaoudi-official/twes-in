<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\Module\Inventory\Application\ReceiptCost\ReceiptCostHistory;
use App\Module\Inventory\Application\ReceiptCost\ReplacedCost;
use App\Module\Inventory\Infrastructure\ApiPlatform\State\Provider\ReceiptCostHistoryProvider;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * What one unit of a receipt cost, who typed it, and each cost that was put right since, the latest first. Read with
 * `product.cost.read` AND `stock.read`: whoever lacks either, or a movement that is no receipt, is told there is no such
 * page.
 */
#[ApiResource(
    shortName: 'ReceiptCostHistory',
    operations: [
        new Get(
            uriTemplate: '/companies/{companyId}/stock-movements/{movementId}/cost',
            provider: ReceiptCostHistoryProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ], 'skip_null_values' => false],
        ),
    ],
)]
final class ReceiptCostHistoryResource
{
    public const string READ = 'receipt_cost_history:read';

    /** Four decimals; none when the product had no cost to value the receipt at. */
    #[ApiProperty(identifier: false, writable: false)]
    #[Groups([self::READ])]
    public ?string $unitCost = null;

    /** Whether somebody typed it; otherwise the stock's average was taken. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public bool $typed = false;

    /** The name of who typed it; none when nobody did, or for an account gone since. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $typedBy = null;

    /** @var list<array{unitCost: string|null, typedBy: string|null, replacedBy: string|null, at: string}> */
    #[ApiProperty(writable: false, schema: [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['unitCost', 'typedBy', 'replacedBy', 'at'],
            'properties' => [
                'unitCost' => ['type' => ['string', 'null'], 'description' => 'The cost it had until then, none when it had none.'],
                'typedBy' => ['type' => ['string', 'null'], 'description' => 'Who had typed that cost, none when nobody had or for an account gone since.'],
                'replacedBy' => ['type' => ['string', 'null'], 'description' => 'Who put it right, none for an account gone since.'],
                'at' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ],
    ])]
    #[Groups([self::READ])]
    public array $corrections = [];

    public static function of(ReceiptCostHistory $history): self
    {
        $resource = new self();
        $resource->unitCost = $history->unitCost;
        $resource->typed = $history->typed;
        $resource->typedBy = $history->typedBy;
        $resource->corrections = \array_map(static fn (ReplacedCost $each): array => ['unitCost' => $each->unitCost, 'typedBy' => $each->typedBy, 'replacedBy' => $each->replacedBy, 'at' => $each->at->format(\DATE_ATOM)], $history->replaced);

        return $resource;
    }
}
