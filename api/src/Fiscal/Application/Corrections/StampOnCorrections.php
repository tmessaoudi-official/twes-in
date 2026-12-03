<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Corrections;

use App\Fiscal\Application\Choices\FiscalChoices;
use App\Fiscal\Domain\ValueObject\StampOnCorrection;
use App\Tenancy\Domain\Model\Company;

/** What a company's credit notes do with their invoice's stamp today: its setting, `StampOnCorrectionSettings`. */
final readonly class StampOnCorrections
{
    public function __construct(private FiscalChoices $choices)
    {
    }

    public function ofCompany(Company $company): StampOnCorrection
    {
        return $this->choices->stampOnCorrection($company);
    }
}
