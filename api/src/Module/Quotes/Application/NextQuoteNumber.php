<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Application;

use App\Module\Quotes\Domain\Exception\QuoteNotDraft;
use App\Module\Quotes\Domain\Repository\QuoteRepository;
use App\Tenancy\Application\Numbering\NextNumber;
use App\Tenancy\Application\Numbering\NoNumberingSeries;
use App\Tenancy\Domain\Exception\InvalidNumbering;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * The number a draft would carry if it were sent now, said on the question before sending, as an invoice's is before
 * issuing: every document numbered for good says what it is about to number. Nothing is taken.
 */
final readonly class NextQuoteNumber
{
    public function __construct(private QuoteRepository $quotes, private NextNumber $next)
    {
    }

    /**
     * @throws QuoteNotFound
     * @throws QuoteNotDraft
     * @throws NoNumberingSeries when the quote's establishment numbers no quote
     * @throws InvalidNumbering  when the company's day comes before the month of the series' last number
     */
    public function of(Company $company, Uuid $id): string
    {
        $quote = $this->quotes->ofIdInCompany($id, $company->getId()) ?? throw new QuoteNotFound();
        $quote->assertDraft('is numbered', sending: true);

        return $this->next->of($company, $quote->getEstablishment(), QuoteWorkflow::DOCUMENT_TYPE);
    }
}
