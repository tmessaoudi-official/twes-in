<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application;

use App\Settings\Application\DeclaresSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * How many days ahead of its day, today included, a cheque or traite still promising money is put on « À surveiller »:
 * seven, « this week », unless the company chose otherwise, as deposited a few days early it clears on its day. Its own
 * class, declared right after the aged balance's bounds, so that the settings page sets it beside the home's last bound
 * and every pair before it keeps its place.
 */
#[AsTaggedItem(priority: -101)]
final readonly class InstrumentWatchSettings implements DeclaresSettings
{
    public const string DAYS = 'watch.instruments_days';
    /** The module's key, as InvoicesModule declares it. */
    private const string MODULE = 'invoices';

    public function settings(): iterable
    {
        yield new SettingDefinition(self::DAYS, SettingType::Int, 7, SettingChain::Parties, [SettingLevel::Company], 'settings.watch.instruments_days', self::MODULE, min: 1, max: 90);
    }
}
