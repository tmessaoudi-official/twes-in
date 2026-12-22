<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Invoices\Application\Deposit\DepositDeductions;
use App\Module\Invoices\Application\InvoiceTotals;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Module\Invoices\Infrastructure\Pdf\TranslatorDepositWording;
use App\Settings\Application\BusinessDefaultSettings;
use App\Settings\Application\PresentationSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingCatalog;
use App\Shared\Domain\ValueObject\KeptWording;
use App\Shared\Infrastructure\Twig\DecimalExtension;
use App\Texts\Application\TextsInForce;
use Symfony\Component\Uid\Uuid;

/** Deposits given back with the wording the API ships, `translations/pdf.<language>.yaml`, and default settings. */
final class ShippedDepositDeductions
{
    public static function of(InvoiceRepository $invoices, InvoiceTotals $totals): DepositDeductions
    {
        $languages = ShippedLanguages::catalogue();
        $translator = ShippedPdfTexts::translator();
        $settings = new ReadSetting(new ResolveSettings(new SettingCatalog([new BusinessDefaultSettings($languages), new PresentationSettings($languages)]), new InMemorySettings()));
        $noOverrides = new class implements TextsInForce {
            public function for(?Uuid $companyId, callable $write, ?KeptWording $kept = null): mixed
            {
                return $write();
            }
        };

        return new DepositDeductions($invoices, $totals, new TranslatorDepositWording($translator, $noOverrides, $settings, new DecimalExtension($translator, $languages)), $settings);
    }
}
