<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Basis;

use App\Fiscal\Application\Choices\FiscalChoices;
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Tenancy\Domain\Model\Company;

/**
 * What a document made now types its prices on: the company's choice. Read once, as the document is made: a price typed
 * tax included means something else read as a net one, so a draft never follows a later change, unlike where its VAT is
 * rounded, which moves a figure and not what a person typed.
 */
final readonly class TaxBases
{
    public function __construct(private FiscalChoices $choices)
    {
    }

    public function ofCompany(Company $company): TaxBasis
    {
        return $this->choices->taxBasis($company);
    }
}
