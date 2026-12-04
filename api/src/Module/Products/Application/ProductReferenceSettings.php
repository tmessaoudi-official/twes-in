<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Application;

use App\Module\Products\Domain\ValueObject\ReferenceFormat;
use App\Settings\Application\DeclaresSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;

/**
 * How a product left without a reference is given one: the company's format, which a category may write its own way
 * (BOI-{SEQ:4} for its bolts) while the number still comes from the company's one counter, and whether that number is
 * taken when the form opens or when it is saved.
 */
final readonly class ProductReferenceSettings implements DeclaresSettings
{
    public const string FORMAT = 'article.reference_format';
    public const string DEFAULT_FORMAT = 'ART-{SEQ:5}';
    public const string RESERVED_ON_OPEN = 'article.reference_reserved_on_open';
    private const string MODULE = 'products';

    public function settings(): iterable
    {
        yield new SettingDefinition(self::FORMAT, SettingType::Text, self::DEFAULT_FORMAT, SettingChain::Articles, [SettingLevel::Company, SettingLevel::ProductCategory], 'settings.article.reference_format', self::MODULE, maxLength: ReferenceFormat::MAX_LENGTH, pattern: ReferenceFormat::PATTERN, patternReason: 'invalid_reference_format');
        // Taken at the save by default, so a form left unsaved spends no number; taken at the opening, the reference the
        // form shows is the one kept, a number left unsaved being skipped.
        yield new SettingDefinition(self::RESERVED_ON_OPEN, SettingType::Bool, false, SettingChain::Articles, [SettingLevel::Company], 'settings.article.reference_reserved_on_open', self::MODULE);
    }
}
