<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Application;

use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Tenancy\Domain\Model\Company;

/**
 * Whom a company tells each kind about itself, as it chose (`NotificationReachSettings`), read in one query per company:
 * the centre asks it before writing a member's row, the preferences before offering a member its switch, so a person
 * is offered a choice about exactly what they are told.
 */
final readonly class NotificationReaches
{
    public function __construct(
        private ReadSetting $settings,
        private NotificationKinds $kinds,
    ) {
    }

    /** @return \Closure(NotificationKind): NotificationReach the company's reach of a kind having one */
    public function of(Company $company): \Closure
    {
        $kinds = $this->kinds->withReach();
        $keys = \array_map(static fn (NotificationKind $kind): string => NotificationReachSettings::PREFIX.$kind->type, $kinds);
        $chosen = $this->settings->texts(new SettingContext($company), $keys);

        return static function (NotificationKind $kind) use ($chosen): NotificationReach {
            $value = $chosen[NotificationReachSettings::PREFIX.$kind->type]
                ?? throw new \LogicException(\sprintf('The notification kind %s has no reach.', $kind->type));

            return NotificationReach::from($value);
        };
    }
}
