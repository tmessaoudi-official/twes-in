<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Customers\Infrastructure\Settings;

use App\Module\Customers\Domain\Repository\CustomerRepository;
use App\Settings\Application\Rules\HoldsSettingRecord;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;

/** The customer a setting is kept at, held while it changes: one merged away handed its settings to the customer kept. */
final readonly class CustomerHeldForSettings implements HoldsSettingRecord
{
    public function __construct(private CustomerRepository $customers)
    {
    }

    public function holds(SettingContext $context, SettingLevel $level): bool
    {
        if (SettingLevel::Customer !== $level || null === $context->customerId || null === $context->company) {
            return true;
        }
        $customer = $this->customers->lockedOfIdInCompany($context->customerId, $context->company->getId());

        return null !== $customer && !$customer->isMergedAway();
    }
}
