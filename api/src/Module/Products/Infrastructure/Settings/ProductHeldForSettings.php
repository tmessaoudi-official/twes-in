<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Settings;

use App\Module\Products\Domain\Repository\ProductRepository;
use App\Settings\Application\Rules\HoldsSettingRecord;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;

/** The product a setting is kept at, held while it changes: one merged away handed its settings to the product kept. */
final readonly class ProductHeldForSettings implements HoldsSettingRecord
{
    public function __construct(private ProductRepository $products)
    {
    }

    public function holds(SettingContext $context, SettingLevel $level): bool
    {
        if (SettingLevel::Product !== $level || null === $context->productId || null === $context->company) {
            return true;
        }
        $product = $this->products->lockedOfIdInCompany($context->productId, $context->company->getId());

        return null !== $product && !$product->isMergedAway();
    }
}
