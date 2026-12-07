<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Closing;

use App\Settings\Application\DeclaresSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;

/**
 * The years the platform keeps a company closed down beyond its country's law: none unless its operators say, never
 * fewer, so the law's years stay the floor. A company closed before keeps the day it was given when it closed.
 */
final readonly class RetentionSettings implements DeclaresSettings
{
    public const string MODULE = 'core';
    public const string EXTRA_YEARS = 'company.retention_extra_years';
    public const int MAX_EXTRA_YEARS = 20;

    public function settings(): iterable
    {
        yield new SettingDefinition(self::EXTRA_YEARS, SettingType::Int, 0, SettingChain::Platform, [SettingLevel::Platform], 'settings.platform.retention_extra_years', self::MODULE, min: 0, max: self::MAX_EXTRA_YEARS);
    }
}
