<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Pdf;

use App\Module\Invoices\Application\Deposit\DepositWording;
use App\Settings\Application\DocumentFormats;
use App\Settings\Application\ReadSetting;
use App\Shared\Infrastructure\Twig\DecimalExtension;
use App\Tenancy\Domain\Model\Company;
use App\Texts\Application\TextsInForce;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The words of deposit lines as a printed document says them: `translations/pdf.<language>.yaml`, `invoice.*`, or what the
 * company wrote in their place, the share and the day written in the formats its documents print with.
 */
final readonly class TranslatorDepositWording implements DepositWording
{
    public function __construct(
        private TranslatorInterface $translator,
        private TextsInForce $texts,
        private ReadSetting $settings,
        private DecimalExtension $decimals,
    ) {
    }

    public function depositLine(Company $company, string $language, string $quoteNumber, ?string $percentage): string
    {
        if (null === $percentage) {
            return $this->texts->for($company->getId(), fn (): string => $this->translator->trans('invoice.deposit_line', ['%number%' => $quoteNumber], 'pdf', $language));
        }
        // 30, 12.5 or 12,5, never 30.000.
        $share = $this->decimals->format($percentage, 0, $language, DocumentFormats::of($this->settings, $company)['numberFormat']);

        return $this->texts->for($company->getId(), fn (): string => $this->translator->trans('invoice.deposit_share_line', ['%share%' => $share, '%number%' => $quoteNumber], 'pdf', $language));
    }

    public function deductionLine(Company $company, string $language, string $depositNumber, \DateTimeImmutable $issueDate): string
    {
        $day = $issueDate->format($this->decimals->datePattern(DocumentFormats::of($this->settings, $company)['dateFormat'], $this->translator->trans('format.date', [], 'pdf', $language)));

        return $this->texts->for($company->getId(), fn (): string => $this->translator->trans('invoice.deduction_line', ['%number%' => $depositNumber, '%date%' => $day], 'pdf', $language));
    }
}
