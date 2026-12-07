<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Purchases\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\Module\Purchases\Infrastructure\ApiPlatform\State\Provider\PurchaseOrderNextNumberProvider;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The number a draft order would carry if it were sent now, which the question before sending says. Nothing is taken:
 * 409 when the order is no longer a draft or its establishment cannot number it today.
 */
#[ApiResource(
    shortName: 'PurchaseOrderNextNumber',
    operations: [
        new Get(
            uriTemplate: '/companies/{companyId}/purchase-orders/{purchaseOrderId}/next-number',
            provider: PurchaseOrderNextNumberProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
        ),
    ],
)]
final class PurchaseOrderNextNumberResource
{
    public const string READ = 'purchase_order_next_number:read';

    #[ApiProperty(identifier: false, required: true)]
    #[Groups([self::READ])]
    public string $number = '';
}
