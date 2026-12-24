<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Settings;

use App\Module\Products\Domain\Repository\ProductCategoryRepository;
use App\Settings\Application\Rules\HoldsSettingRecord;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;

/** The product category a setting is kept at, held while it changes: one merged away handed its settings to the category kept. */
final readonly class ProductCategoryHeldForSettings implements HoldsSettingRecord
{
    public function __construct(private ProductCategoryRepository $categories)
    {
    }

    public function holds(SettingContext $context, SettingLevel $level): bool
    {
        if (SettingLevel::ProductCategory !== $level || null === $context->productCategoryId || null === $context->company) {
            return true;
        }

        return null !== $this->categories->lockedOfIdInCompany($context->productCategoryId, $context->company->getId());
    }
}
