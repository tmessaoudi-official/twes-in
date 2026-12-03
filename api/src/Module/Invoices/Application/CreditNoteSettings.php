<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application;

use App\Settings\Application\DeclaresSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Whether a credit note starts with its goods coming back to stock: no line by default, as before the setting, so
 * whoever writes it ticks what came back; or every line of goods, a service never, which no shelf takes back, for a
 * shop whose credit notes are mostly returns. Only where the note starts changes: each line stays someone's to untick
 * before it is issued. ManageInvoices reads it when it drafts a credit note. The key is written out, as the label gate
 * reads it from the source. Declared after which main contact a merge of customers keeps (-152), on a row of its own.
 */
#[AsTaggedItem(priority: -155)]
final readonly class CreditNoteSettings implements DeclaresSettings
{
    public const string RETURNED_BY_DEFAULT = 'credit_note.returned_by_default';

    /** The module's key, as InvoicesModule declares it. */
    private const string MODULE = 'invoices';

    public function settings(): iterable
    {
        yield new SettingDefinition('credit_note.returned_by_default', SettingType::Bool, false, SettingChain::Parties, [SettingLevel::Company], 'settings.credit_note.returned_by_default', self::MODULE);
    }
}
