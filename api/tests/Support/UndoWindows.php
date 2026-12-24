<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Records\Application\RecordsUndoSettings;
use App\Records\Application\RecordsUndoWindow;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingCatalog;

/** The undo window of a unit test: the operator's day, no company having chosen another. */
final class UndoWindows
{
    public static function ofADay(): RecordsUndoWindow
    {
        return new RecordsUndoWindow(new ReadSetting(new ResolveSettings(new SettingCatalog([new RecordsUndoSettings('PT24H')]), new InMemorySettings())), 'PT24H');
    }
}
