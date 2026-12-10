<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Export;

use App\Settings\Application\DeclaresSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use App\Shared\Application\Spreadsheet\FileMoments;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * How the company's files write a moment: on its own clock with the zone named, as a person reads it and as by default,
 * or ISO 8601 with the company's offset, for a file fed to another program. Declared after the accountant's account
 * columns, so the settings page draws it on a row of its own.
 */
#[AsTaggedItem(priority: -222)]
final readonly class ExportMomentsSettings implements DeclaresSettings
{
    public const string MOMENTS = 'export.moments';
    private const string MODULE = 'core';

    public function settings(): iterable
    {
        // The key and its choices written out, as the setting-labels gate reads them.
        yield new SettingDefinition('export.moments', SettingType::Enum, 'local', SettingChain::Parties, [SettingLevel::Company], 'settings.export.moments', self::MODULE, choices: ['local', 'iso8601']);
    }

    /** The way the company's files write a moment, on its own zone. */
    public static function of(ReadSetting $settings, Company $company): FileMoments
    {
        return FileMoments::chosen(
            $settings->text(new SettingContext($company), self::MOMENTS),
            new \DateTimeZone($company->getTimezone()),
        );
    }
}
