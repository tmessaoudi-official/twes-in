<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Corrections;

use App\Settings\Application\DeclaresSettings;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * What a credit note does with the fixed charge per document its invoice charged, the stamp: given back once, all of it
 * on the credit note completing the invoice, or kept. No text found says either (accountant packet Q2: the stamp falls
 * due when the invoice is issued, art. 119-I 7°, and nothing provides for giving it back), so the company chooses,
 * starting from its preset's `corrections.stamp`. A credit note keeps the choice it was issued under, so a change
 * moves only what is drafted afterwards; once at most holds either way. The key and its choices are written out, as
 * the label gate reads them; a test keeps them StampOnCorrection's cases. Declared after whether a credit note's goods
 * come back to stock (-155), on a row of its own.
 */
#[AsTaggedItem(priority: -156)]
final readonly class StampOnCorrectionSettings implements DeclaresSettings
{
    public const string STAMP = 'credit_note.stamp';

    /** The invoices module's key: only a company issuing invoices makes credit notes. */
    private const string MODULE = 'invoices';

    public function settings(): iterable
    {
        yield new SettingDefinition('credit_note.stamp', SettingType::Enum, 'given_back_once', SettingChain::Parties, [SettingLevel::Company], 'settings.credit_note.stamp', self::MODULE, choices: ['given_back_once', 'kept']);
    }
}
