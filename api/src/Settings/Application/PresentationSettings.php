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
use App\Shared\Application\Languages;

/**
 * The presentation chain (docs/SPEC.md § 3 Settings): the look of the application, which a company or a role may
 * set as a default and each person may override, and each person's own list layouts and saved views. The web
 * registry (web/src/app/shared/settings/settings-registry.ts) declares the same keys and defaults for the pages
 * shown before anyone signs in.
 */
final readonly class PresentationSettings implements DeclaresSettings
{
    public const string MODULE = 'core';

    /** The screens' language, which a person's account keeps a copy of for the mails sent while nobody is signed in. */
    public const string LANGUAGE = 'presentation.language';

    public function __construct(private Languages $languages)
    {
    }
    private const string LIST = '/^presentation\.list\.[a-z][a-z0-9-]*\z/';
    private const string LIST_VIEWS = '/^presentation\.list\.[a-z][a-z0-9-]*\.views\z/';

    public function settings(): iterable
    {
        $shared = [SettingLevel::Company, SettingLevel::Role, SettingLevel::User];
        $chain = SettingChain::Presentation;

        yield new SettingDefinition('presentation.accent', SettingType::Colour, '#1f6feb', $chain, $shared, 'settings.presentation.accent', self::MODULE);
        yield new SettingDefinition('presentation.scheme', SettingType::Enum, 'auto', $chain, $shared, 'settings.presentation.scheme', self::MODULE, choices: ['auto', 'light', 'dark']);
        // How strongly the accent colours the grounds: the person's own, as a scheme is. A new account starts vivid; the
        // accounts that existed when it came kept the calmer look they had (migration Version20261102070000).
        yield new SettingDefinition('presentation.theme-preset', SettingType::Enum, 'vif', $chain, [SettingLevel::User], 'settings.presentation.theme_preset', self::MODULE, choices: ['calme', 'vif']);
        yield new SettingDefinition('presentation.density', SettingType::Enum, 'comfortable', $chain, $shared, 'settings.presentation.density', self::MODULE, choices: ['comfortable', 'compact']);
        yield new SettingDefinition('presentation.sidebar', SettingType::Enum, 'expanded', $chain, $shared, 'settings.presentation.sidebar', self::MODULE, choices: ['expanded', 'rail']);
        yield new SettingDefinition('presentation.sidebar-settings', SettingType::Enum, 'expanded', $chain, $shared, 'settings.presentation.sidebar_settings', self::MODULE, choices: ['expanded', 'rail']);
        yield new SettingDefinition('presentation.plan-labels', SettingType::Enum, 'code', $chain, $shared, 'settings.presentation.plan_labels', self::MODULE, choices: ['code', 'name', 'both']);
        // Whether the stock map opens on its plan or its volume, which is for looking only: the plan until a person, a role
        // or the company chooses.
        yield new SettingDefinition('presentation.stock-map-view', SettingType::Enum, 'plan', $chain, $shared, 'settings.presentation.stock_map_view', self::MODULE, choices: ['plan', 'volume']);
        // How many rows a list shows per page, one choice for every list: `auto` is each list's own first size, and a list
        // that does not offer the size chosen shows its own first too.
        yield new SettingDefinition('presentation.page-size', SettingType::Enum, 'auto', $chain, $shared, 'settings.presentation.page_size', self::MODULE, choices: ['auto', '10', '25', '50', '100', '200']);
        // What a margin in percent is said as on every screen saying one: a share of the price until a company, a role or a
        // person reads it as a share of the cost, a markup. The API answers both; the screens say the one chosen.
        yield new SettingDefinition('presentation.margin-basis', SettingType::Enum, 'margin', $chain, $shared, 'settings.presentation.margin_basis', self::MODULE, choices: ['margin', 'markup']);
        // What an expense line added or removed keeps of the others typed taxes included: their nets until a company, a role
        // or a person keeps their totals instead, whose nets are then worked out again.
        yield new SettingDefinition('presentation.expense-line-change', SettingType::Enum, 'nets', $chain, $shared, 'settings.presentation.expense_line_change', self::MODULE, choices: ['nets', 'totals']);
        // How the serial numbers of a piece received are typed: one column, as a scanner writes them, or one field per piece.
        yield new SettingDefinition('presentation.receive-serials', SettingType::Enum, 'column', $chain, $shared, 'settings.presentation.receive_serials', self::MODULE, choices: ['column', 'fields']);
        yield new SettingDefinition('presentation.language', SettingType::Enum, $this->languages->default(), $chain, $shared, 'settings.presentation.language', self::MODULE, choices: $this->languages->interface());
        // « Montrer ce qui arrive »: the vision's parts not built yet, marked. Hidden until someone shows them: the operator
        // for the whole installation, a company for its members, a member for themself.
        yield new SettingDefinition('presentation.show-coming', SettingType::Bool, false, $chain, [SettingLevel::Platform, ...$shared], 'settings.presentation.show_coming', self::MODULE);
        // The beep and the buzz a scan gives when the camera reads a code (docs/SPEC.md § 7, 2026-09-24 12:40 row 13): on until
        // a company, a role or a person turns it off, since a quiet counter and a loud warehouse differ.
        yield new SettingDefinition('presentation.scan-feedback', SettingType::Bool, true, $chain, $shared, 'settings.presentation.scan_feedback', self::MODULE);
        // How long a code must have left the camera's view before it counts again (docs/SPEC.md § 7, 2026-09-24 12:40 row 13): a
        // company's pace at the counter, in milliseconds, within a range a frame or two of blur cannot undercut.
        yield new SettingDefinition('presentation.scan-recount-ms', SettingType::Int, 700, $chain, [SettingLevel::Company], 'settings.presentation.scan_recount_ms', self::MODULE, min: 200, max: 5000);
        // Each person's single-key shortcuts (docs/SPEC.md § 7, 2026-09-24 22:51, row 125): C, N, E and / until they choose.
        // Nothing but the person sets them, and the web reads each key defensively, as it reads a list layout.
        yield new SettingDefinition('presentation.shortcuts', SettingType::Json, null, $chain, [SettingLevel::User], 'settings.presentation.shortcuts', self::MODULE);
        // How dates and numbers are written, on screen and on printed documents (docs/SPEC.md § 7, 2026-09-25 12:45, row 130):
        // `auto` follows the language, which is what everything printed before these keys existed.
        yield new SettingDefinition('presentation.date-format', SettingType::Enum, 'auto', $chain, $shared, 'settings.presentation.date_format', self::MODULE, choices: ['auto', 'dmy', 'mdy', 'ymd', 'dmy-dots']);
        yield new SettingDefinition('presentation.number-format', SettingType::Enum, 'auto', $chain, $shared, 'settings.presentation.number_format', self::MODULE, choices: ['auto', 'space-comma', 'dot-comma', 'comma-dot']);
        // The menu sections a person folded (docs/SPEC.md § 7, 2026-09-26 12:05, row 152), as `<menu>.<section>`: each
        // person's own, remembered on every device; a section holding the current page opens whatever this says.
        yield new SettingDefinition('presentation.folded-sections', SettingType::Json, null, $chain, [SettingLevel::User], 'settings.presentation.folded_sections', self::MODULE);
        // Whether the Paramètres list is folded to its 80 px rail (docs/SPEC.md § 7, 2026-09-26 11:17, row 151): each
        // person's own. `presentation.sidebar-settings` is the MAIN menu's fold inside the settings area, not this list's.
        yield new SettingDefinition('presentation.settings-list', SettingType::Enum, 'expanded', $chain, [SettingLevel::User], 'settings.presentation.settings_list', self::MODULE, choices: ['expanded', 'rail']);
        yield new SettingDefinition('presentation.list.<id>', SettingType::Json, null, $chain, [SettingLevel::User], 'settings.presentation.list', self::MODULE, keyPattern: self::LIST);
        yield new SettingDefinition('presentation.list.<id>.views', SettingType::Json, null, $chain, [SettingLevel::User], 'settings.presentation.list_views', self::MODULE, keyPattern: self::LIST_VIEWS);
    }
}
