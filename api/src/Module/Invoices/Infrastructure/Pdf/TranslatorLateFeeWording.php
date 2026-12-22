<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Pdf;

use App\Module\Invoices\Application\Reminder\LateFeeWording;
use App\Tenancy\Domain\Model\Company;
use App\Texts\Application\TextsInForce;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The late fee's line as a printed document says it: `translations/pdf.<language>.yaml`, `invoice.late_fee_line`, or what
 * the company wrote in its place.
 */
final readonly class TranslatorLateFeeWording implements LateFeeWording
{
    public function __construct(private TranslatorInterface $translator, private TextsInForce $texts)
    {
    }

    public function lateFeeLine(Company $company, string $language, string $invoiceNumber, int $stage, int $daysLate): string
    {
        return $this->texts->for($company->getId(), fn (): string => $this->translator->trans('invoice.late_fee_line', ['%number%' => $invoiceNumber, '%stage%' => $stage, '%days%' => $daysLate, '%count%' => $daysLate], 'pdf', $language));
    }
}
