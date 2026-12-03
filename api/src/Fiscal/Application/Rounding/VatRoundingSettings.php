<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Rounding;

use App\Settings\Application\DeclaresSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Where a document's VAT is rounded: once per rate on the lines' summed base, or line by line and then added up. Tax
 * arithmetic is preset data, and the preset still says where a company starts (`rounding.vat_point`, its country's
 * default) and which points it may choose (`rounding.vat_points`): no Tunisian text says where (accountant packet Q16),
 * while EN 16931 BR-CO-17, which France's e-invoicing formats follow, rounds once per category. The company's alone, as
 * every document it issues is computed one way. A document keeps the point it was issued, sent or validated under, so a
 * change moves only what is drafted afterwards. The key and its choices are written out, as the label gate reads them;
 * a test keeps them RoundingPoint's cases. Declared after the products' photo setting (-231), closing the parties'
 * section on a row of its own.
 */
#[AsTaggedItem(priority: -240)]
final readonly class VatRoundingSettings implements DeclaresSettings
{
    public const string POINT = 'document.vat_rounding_point';
    private const string MODULE = 'core';

    public function settings(): iterable
    {
        yield new SettingDefinition('document.vat_rounding_point', SettingType::Enum, 'per_rate_group', SettingChain::Parties, [SettingLevel::Company], 'settings.document.vat_rounding_point', self::MODULE, choices: ['per_rate_group', 'per_line']);
    }
}
