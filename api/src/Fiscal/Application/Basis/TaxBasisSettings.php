<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Basis;

use App\Settings\Application\DeclaresSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Whether the prices typed on a company's documents are net of tax or already include it. The preset says where a
 * company starts (`rounding.tax_basis`) and what it may choose (`rounding.tax_bases`), as it does for where VAT is
 * rounded; both allow net prices alone, so the setting is offered nowhere yet (TaxBasisAllowed). The company's alone,
 * and a document keeps the basis it was made on. The key and its choices are written out, as the label gate reads them.
 */
#[AsTaggedItem(priority: -241)]
final readonly class TaxBasisSettings implements DeclaresSettings
{
    public const string BASIS = 'document.tax_basis';

    private const string MODULE = 'core';

    public function settings(): iterable
    {
        yield new SettingDefinition('document.tax_basis', SettingType::Enum, 'exclusive', SettingChain::Parties, [SettingLevel::Company], 'settings.document.tax_basis', self::MODULE, choices: ['exclusive', 'inclusive']);
    }
}
