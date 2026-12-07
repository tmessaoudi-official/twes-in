<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Invitation;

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
 * How many days an invitation's link works, the company's: an owner inviting someone away for two weeks gives it two
 * weeks. Seven by default, one to thirty: a link open for months is a way into the company for whoever finds the mail
 * later, and one gone within a day misses the person away for a weekend. The links that prove an account (a signup, a
 * password reset) stay the operator's and short. Declared after whether admins give the admin role, on a row of its own.
 */
#[AsTaggedItem(priority: -206)]
final readonly class InvitationSettings implements DeclaresSettings
{
    public const string VALID_DAYS = 'members.invitation_valid_days';
    /** The core's settings belong to no module. */
    private const string MODULE = 'core';

    public function settings(): iterable
    {
        // The key written out, as the setting-labels gate reads it from the source.
        yield new SettingDefinition('members.invitation_valid_days', SettingType::Int, 7, SettingChain::Parties, [SettingLevel::Company], 'settings.members.invitation_valid_days', self::MODULE, min: 1, max: 30);
    }

    /** How long an invitation the company sends now works. */
    public static function validFor(ReadSetting $settings, Company $company): \DateInterval
    {
        return new \DateInterval('P'.$settings->integer(new SettingContext($company), self::VALID_DAYS).'D');
    }
}
