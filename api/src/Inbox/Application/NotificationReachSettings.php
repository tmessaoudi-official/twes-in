<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Application;

use App\Settings\Application\DeclaresSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Who is told what happens to the company itself, the company's choice for each such kind: its owners, its owners and
 * admins, or every member. Each defaults to whom the kind has always been told, which its declaration names as its
 * reach; NotificationReachesTest holds every kind with a reach to one setting here, of that default. A business where
 * everyone should know support is in, or where the admins run the subscription, widens it; one where a newcomer's
 * arrival is the owners' affair narrows it. Declared last in their section.
 */
#[AsTaggedItem(priority: -250)]
final readonly class NotificationReachSettings implements DeclaresSettings
{
    /** Every kind with a reach is read under this prefix, followed by its type. */
    public const string PREFIX = 'notifications.reach.';

    /** The core's settings belong to no module. */
    private const string MODULE = 'core';

    public function settings(): iterable
    {
        // The keys and choices written out, as the setting-labels gate reads them from the source; the choices are
        // NotificationReach's cases.
        yield new SettingDefinition('notifications.reach.invitation.accepted', SettingType::Enum, 'everyone', SettingChain::Parties, [SettingLevel::Company], 'settings.notifications.reach.invitation_accepted', self::MODULE, choices: ['owners', 'owners_and_admins', 'everyone']);
        yield new SettingDefinition('notifications.reach.company.closed_down', SettingType::Enum, 'everyone', SettingChain::Parties, [SettingLevel::Company], 'settings.notifications.reach.company_closed_down', self::MODULE, choices: ['owners', 'owners_and_admins', 'everyone']);
        yield new SettingDefinition('notifications.reach.company.reopened', SettingType::Enum, 'everyone', SettingChain::Parties, [SettingLevel::Company], 'settings.notifications.reach.company_reopened', self::MODULE, choices: ['owners', 'owners_and_admins', 'everyone']);
        yield new SettingDefinition('notifications.reach.company.removal_near', SettingType::Enum, 'owners', SettingChain::Parties, [SettingLevel::Company], 'settings.notifications.reach.company_removal_near', self::MODULE, choices: ['owners', 'owners_and_admins', 'everyone']);
        yield new SettingDefinition('notifications.reach.support_access.granted', SettingType::Enum, 'owners', SettingChain::Parties, [SettingLevel::Company], 'settings.notifications.reach.support_access_granted', self::MODULE, choices: ['owners', 'owners_and_admins', 'everyone']);
        yield new SettingDefinition('notifications.reach.support_access.ended', SettingType::Enum, 'owners', SettingChain::Parties, [SettingLevel::Company], 'settings.notifications.reach.support_access_ended', self::MODULE, choices: ['owners', 'owners_and_admins', 'everyone']);
        yield new SettingDefinition('notifications.reach.subscription.set', SettingType::Enum, 'owners', SettingChain::Parties, [SettingLevel::Company], 'settings.notifications.reach.subscription_set', self::MODULE, choices: ['owners', 'owners_and_admins', 'everyone']);
        yield new SettingDefinition('notifications.reach.subscription.stopped', SettingType::Enum, 'owners', SettingChain::Parties, [SettingLevel::Company], 'settings.notifications.reach.subscription_stopped', self::MODULE, choices: ['owners', 'owners_and_admins', 'everyone']);
        yield new SettingDefinition('notifications.reach.subscription.lapsing', SettingType::Enum, 'owners', SettingChain::Parties, [SettingLevel::Company], 'settings.notifications.reach.subscription_lapsing', self::MODULE, choices: ['owners', 'owners_and_admins', 'everyone']);
        yield new SettingDefinition('notifications.reach.subscription.payment_decided', SettingType::Enum, 'owners', SettingChain::Parties, [SettingLevel::Company], 'settings.notifications.reach.subscription_payment_decided', self::MODULE, choices: ['owners', 'owners_and_admins', 'everyone']);
        yield new SettingDefinition('notifications.reach.installation.update_available', SettingType::Enum, 'owners', SettingChain::Parties, [SettingLevel::Company], 'settings.notifications.reach.installation_update_available', self::MODULE, choices: ['owners', 'owners_and_admins', 'everyone']);
        yield new SettingDefinition('notifications.reach.installation.address_moved', SettingType::Enum, 'owners', SettingChain::Parties, [SettingLevel::Company], 'settings.notifications.reach.installation_address_moved', self::MODULE, choices: ['owners', 'owners_and_admins', 'everyone']);
        yield new SettingDefinition('notifications.reach.installation.security_updated', SettingType::Enum, 'owners', SettingChain::Parties, [SettingLevel::Company], 'settings.notifications.reach.installation_security_updated', self::MODULE, choices: ['owners', 'owners_and_admins', 'everyone']);
    }
}
