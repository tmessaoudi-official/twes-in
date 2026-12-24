<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Rounding;

use App\Fiscal\Application\Choices\FiscalChoices;
use App\Fiscal\Domain\Calculation\RoundingPoint;
use App\Tenancy\Domain\Model\Company;

/**
 * Where a document's VAT is rounded: the point it kept when issued, sent, validated or given up; once per rate for one
 * made before documents kept theirs, the only point there was; else, for a draft, the company's choice today. A class of
 * its own, as a settings declaration cannot read the catalogue it is part of.
 */
final readonly class VatRoundingPoints
{
    public function __construct(private FiscalChoices $choices)
    {
    }

    public function ofCompany(Company $company): RoundingPoint
    {
        return $this->choices->vatRoundingPoint($company);
    }

    /** @param bool $draft whether the document is still a draft, which follows the company's choice until it is made */
    public function ofDocument(Company $company, ?RoundingPoint $kept, bool $draft): RoundingPoint
    {
        return $kept ?? ($draft ? $this->ofCompany($company) : RoundingPoint::PerRateGroup);
    }
}
