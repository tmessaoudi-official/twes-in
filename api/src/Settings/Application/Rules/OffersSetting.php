<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Application\Rules;

use App\Settings\Application\SettingContext;

/**
 * A setting some companies have no choice in: their country allows one answer alone. A screen lists it only where it is
 * offered, as a choice of one value would be a switch that does nothing; the rule still refuses any other way in.
 */
interface OffersSetting extends GovernsSetting
{
    public function offered(SettingContext $context): bool;
}
