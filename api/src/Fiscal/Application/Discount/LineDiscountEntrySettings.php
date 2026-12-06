<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Discount;

use App\Settings\Application\DeclaresSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * How a person types a line's discount given as an amount: for the whole line, as by default, or for each unit, which
 * the invoice and quote forms multiply by the line's quantity before sending it. Only the typing changes: the line still
 * stores, works out and prints the whole line's discount, at most its total, so the calculator never reads this. The
 * invoice and quote options carry it to the forms. Declared after where VAT is rounded (-240), the parties' last
 * setting, on a row of its own, so no field before it moves.
 */
#[AsTaggedItem(priority: -245)]
final readonly class LineDiscountEntrySettings implements DeclaresSettings
{
    public const string KEY = 'document.line_discount_amount_entry';
    public const string PER_LINE = 'per_line';
    public const string PER_UNIT = 'per_unit';
    /** Not a module: invoices and quotes both type their lines' discounts this way. */
    private const string MODULE = 'core';

    public function settings(): iterable
    {
        // The key and its choices written out, as the setting-labels gate reads them.
        yield new SettingDefinition('document.line_discount_amount_entry', SettingType::Enum, 'per_line', SettingChain::Parties, [SettingLevel::Company], 'settings.document.line_discount_amount_entry', self::MODULE, choices: ['per_line', 'per_unit']);
    }

    /** How the company types a line's discount amount, as the forms are told it. */
    public static function entryOf(ReadSetting $settings, Company $company): string
    {
        return self::PER_UNIT === $settings->value(new SettingContext($company), self::KEY) ? self::PER_UNIT : self::PER_LINE;
    }
}
