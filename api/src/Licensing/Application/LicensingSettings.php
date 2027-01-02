<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Application;

use App\Licensing\Domain\ValueObject\LicensingDefaults;
use App\Licensing\Domain\ValueObject\SubscriptionTerms;
use App\Licensing\Domain\ValueObject\UnpaidMode;
use App\Settings\Application\DeclaresSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;

/**
 * The platform's licensing defaults (docs/SPEC.md § 7, 2026-09-17). They live in the platform chain only, which operators
 * alone change: declared in a business chain, a company's admin could edit the company level and set their own lock.
 * A subscription's own terms override them per company.
 */
final readonly class LicensingSettings implements DeclaresSettings
{
    public const string MODULE = 'core';
    public const string GRACE_DAYS = 'licensing.grace_days';
    public const string UNPAID_MODE = 'licensing.unpaid_mode';
    public const string HOLD_DAYS = 'licensing.hold_days';

    public function settings(): iterable
    {
        $chain = SettingChain::Platform;
        $platform = [SettingLevel::Platform];

        yield new SettingDefinition(self::GRACE_DAYS, SettingType::Int, 7, $chain, $platform, 'settings.platform.licensing_grace_days', self::MODULE, min: 0, max: SubscriptionTerms::MAX_GRACE_DAYS);
        yield new SettingDefinition(self::UNPAID_MODE, SettingType::Enum, UnpaidMode::ReadOnly->value, $chain, $platform, 'settings.platform.licensing_unpaid_mode', self::MODULE, choices: \array_map(static fn (UnpaidMode $mode): string => $mode->value, UnpaidMode::cases()));
        yield new SettingDefinition(self::HOLD_DAYS, SettingType::Int, LicensingDefaults::DEFAULT_HOLD_DAYS, $chain, $platform, 'settings.platform.licensing_hold_days', self::MODULE, min: 0, max: SubscriptionTerms::MAX_GRACE_DAYS);
    }
}
