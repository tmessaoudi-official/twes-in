<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Settings;

use App\Identity\Application\Account\PersonalLanguage;
use App\Settings\Application\PresentationSettings;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use Symfony\Component\Uid\Uuid;

/** Answers `PersonalLanguage` from the settings: the screen language stored at the person's own level, if it still applies. */
final readonly class SettingsPersonalLanguage implements PersonalLanguage
{
    public function __construct(private ResolveSettings $resolve)
    {
    }

    public function ownOf(Uuid $userId): ?string
    {
        $own = $this->resolve->one(new SettingContext(userId: $userId), PresentationSettings::LANGUAGE)->explicit[SettingLevel::User->value] ?? null;

        return \is_string($own) ? $own : null;
    }
}
