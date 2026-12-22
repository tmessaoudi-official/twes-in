<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Application\Rules;

use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A module holding the record a setting is kept at while the setting changes. A setting names its record by a path no
 * foreign key guards, so one stored while the record is merged away or deleted would be left where nothing reads it.
 */
#[AutoconfigureTag('app.settings.records')]
interface HoldsSettingRecord
{
    /** Whether the record of that level still keeps settings, held until the change ends; true for a level of another module's. */
    public function holds(SettingContext $context, SettingLevel $level): bool;
}
