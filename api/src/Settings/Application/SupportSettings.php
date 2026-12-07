<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Application;

use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use App\Shared\Domain\Service\ContactRules;

/**
 * How a company reaches the people who run the platform, which the help panel offers every signed-in person under
 * « Nous contacter ». Kept apart from the publisher's contact the legal pages name (`legal.publisher.*`): that one is
 * the registered office's, this one is the line a shop calls when the counter is stuck, often a mobile and its
 * WhatsApp. Each is empty until an operator fills it in, and an empty one is not offered.
 */
final readonly class SupportSettings implements DeclaresSettings
{
    public const string MODULE = 'core';
    public const string PHONE = 'support.phone';
    public const string WHATSAPP = 'support.whatsapp';
    public const string EMAIL = 'support.email';
    /** The monitor's public status page, which the footer of every page links to, signed out too (`/api/health`). */
    public const string STATUS_URL = 'support.status_url';

    // Each also takes the empty value, which is how a channel is taken away. A phone is judged by its country's numbering
    // plan and kept international (E.164), so signs alone (`------`) never make a link that calls nothing, and WhatsApp
    // gets the country's code first it needs to open a chat; the status page is an https address, opened by people who
    // are not signed in. Both judged when they change, as every phone and web address a setting holds.

    public function settings(): iterable
    {
        $chain = SettingChain::Platform;
        $platform = [SettingLevel::Platform];

        yield new SettingDefinition(self::PHONE, SettingType::Text, '', $chain, $platform, 'settings.platform.support.phone', self::MODULE, phone: true);
        yield new SettingDefinition(self::WHATSAPP, SettingType::Text, '', $chain, $platform, 'settings.platform.support.whatsapp', self::MODULE, phone: true);
        yield new SettingDefinition(self::EMAIL, SettingType::Text, '', $chain, $platform, 'settings.platform.support.email', self::MODULE, maxLength: ContactRules::EMAIL_MAX, pattern: ContactRules::EMAIL_OR_EMPTY, patternReason: 'invalid_email');
        yield new SettingDefinition(self::STATUS_URL, SettingType::Text, '', $chain, $platform, 'settings.platform.support.status_url', self::MODULE, url: true);
    }
}
