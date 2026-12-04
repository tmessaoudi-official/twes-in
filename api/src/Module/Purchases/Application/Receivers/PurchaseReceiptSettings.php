<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Purchases\Application\Receivers;

use App\Settings\Application\DeclaresSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingChain;
use App\Settings\Domain\ValueObject\SettingDefinition;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Settings\Domain\ValueObject\SettingType;
use App\Shared\Domain\ValueObject\ReceiverRule;
use App\Tenancy\Domain\Model\Company;

/**
 * Whether a receipt names who of the shop received the vendor's goods: the company's to say, once for all its orders,
 * asked when the person recording wishes by default; and how far above what was ordered a vendor's delivery may go, as
 * vendors round up to their packs. The keys and the choices are written out because the label gate
 * reads them from the source; a test keeps them equal to the constant and to `ReceiverRule`.
 */
final readonly class PurchaseReceiptSettings implements DeclaresSettings
{
    public const string RECEIVER = 'purchase_receipt.receiver';
    public const string OVER_RECEIPT_TOLERANCE = 'purchase_receipt.over_receipt_tolerance_percent';
    /** The module's key, as PurchasesModule declares it. */
    private const string MODULE = 'purchases';

    public function settings(): iterable
    {
        yield new SettingDefinition('purchase_receipt.receiver', SettingType::Enum, 'optional', SettingChain::Parties, [SettingLevel::Company], 'settings.purchase_receipt.receiver', self::MODULE, choices: ['off', 'optional', 'required']);
        yield new SettingDefinition('purchase_receipt.over_receipt_tolerance_percent', SettingType::Int, 0, SettingChain::Parties, [SettingLevel::Company], 'settings.purchase_receipt.over_receipt_tolerance_percent', self::MODULE, min: 0, max: 100);
    }

    /** The company's rule, read once for whatever a request does with its receipts. */
    public static function receiverRule(ReadSetting $settings, Company $company): ReceiverRule
    {
        return ReceiverRule::tryFrom($settings->text(new SettingContext($company), self::RECEIVER)) ?? ReceiverRule::Optional;
    }

    /** How far above what was ordered a receipt may bring, in percent of each line's quantity; 0 refuses any excess. */
    public static function overReceiptTolerance(ReadSetting $settings, Company $company): int
    {
        return $settings->integer(new SettingContext($company), self::OVER_RECEIPT_TOLERANCE);
    }
}
