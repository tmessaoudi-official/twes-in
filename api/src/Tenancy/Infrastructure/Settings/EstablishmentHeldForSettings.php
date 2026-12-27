<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Settings;

use App\Settings\Application\Rules\HoldsSettingRecord;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Tenancy\Domain\Repository\EstablishmentRepository;

/** The establishment a setting is kept at, held while it changes: one deleted took its settings with it. */
final readonly class EstablishmentHeldForSettings implements HoldsSettingRecord
{
    public function __construct(private EstablishmentRepository $establishments)
    {
    }

    public function holds(SettingContext $context, SettingLevel $level): bool
    {
        if (SettingLevel::Establishment !== $level || null === $context->establishmentId || null === $context->company) {
            return true;
        }

        return null !== $this->establishments->lockedOfIdInCompany($context->establishmentId, $context->company->getId());
    }
}
