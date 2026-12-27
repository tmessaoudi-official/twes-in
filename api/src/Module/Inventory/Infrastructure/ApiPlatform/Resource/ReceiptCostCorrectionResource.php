<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Put;
use App\Module\Inventory\Infrastructure\ApiPlatform\State\Processor\CorrectReceiptCostProcessor;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * « Corriger le coût »: the cost a receipt was given wrong, put right by a cost reader with stock.write and
 * product.cost.read. The answer is the receipt; a movement that is no receipt, or a caller without either permission,
 * answers 404; a cost changed since it was shown, a receipt taken back, one still waiting for its first cost or one of a
 * product merged away or of a closed period, 409; a cost that is not an amount or is the one it has, 422.
 */
#[ApiResource(
    shortName: 'ReceiptCostCorrection',
    operations: [
        new Put(
            uriTemplate: '/companies/{companyId}/stock-movements/{movementId}/cost',
            processor: CorrectReceiptCostProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            output: StockMovementResource::class,
            normalizationContext: ['groups' => [StockMovementResource::READ]],
            denormalizationContext: ['groups' => [self::WRITE]],
            validationContext: ['groups' => [self::WRITE]],
        ),
    ],
)]
final class ReceiptCostCorrectionResource
{
    public const string WRITE = 'receipt_cost_correction:write';

    /** What one unit really cost, up to four decimals. */
    #[ApiProperty(schema: ['type' => 'string', 'maxLength' => 16, 'example' => '1200.5'])]
    #[Assert\NotBlank(groups: [self::WRITE])]
    #[Assert\Type('string', groups: [self::WRITE])]
    #[Groups([self::WRITE])]
    public string $unitCost = '';

    /** The cost it replaces, as it was shown (`unitCost` of the receipt's cost); null when the receipt had none. */
    #[ApiProperty(required: true, schema: ['type' => ['string', 'null'], 'example' => '12000.5000'])]
    #[Groups([self::WRITE])]
    public ?string $replaces = null;

    /** Where the company leaves the choice to the receipt: whether the product now costs this or the new average. */
    #[Assert\Choice(choices: ['average', 'last'], groups: [self::WRITE])]
    #[Groups([self::WRITE])]
    public ?string $applyCost = null;
}
