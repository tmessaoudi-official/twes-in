<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Customers\Infrastructure\Settings;

use App\Module\Customers\Domain\Repository\CustomerGroupRepository;
use App\Settings\Application\Rules\HoldsSettingRecord;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;

/** The customer group a setting is kept at, held while it changes: one deleted took its settings with it. */
final readonly class CustomerGroupHeldForSettings implements HoldsSettingRecord
{
    public function __construct(private CustomerGroupRepository $groups)
    {
    }

    public function holds(SettingContext $context, SettingLevel $level): bool
    {
        if (SettingLevel::CustomerGroup !== $level || null === $context->customerGroupId || null === $context->company) {
            return true;
        }

        return null !== $this->groups->lockedOfIdInCompany($context->customerGroupId, $context->company->getId());
    }
}
