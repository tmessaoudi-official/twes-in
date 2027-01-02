<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Infrastructure\TaxUse;

use App\Fiscal\Application\Regime\ExcludedTaxFamilies;
use App\Tenancy\Domain\Model\Company;

/**
 * The one way a module's statement asks what `ExcludedTaxFamilies::regimeLeavingOut` decides at issue: whether a tax a
 * document carries is of a family its customer's regime or its company's own leaves out. A module hands the statement
 * of its document's tax ids and the column of its customer's regime, which it joins itself, as the customer is its own
 * to read; this names only the Fiscal context's tables.
 */
final readonly class LeftOutTaxes
{
    public function __construct(private ExcludedTaxFamilies $excluded)
    {
    }

    /**
     * True when one of the taxes the statement lists (its column `tax_component_id`) is left out; its parameter is
     * `:company_left_out`, which `parameters()` binds. Whether anything can be left out at all is asked before the taxes
     * are read: for most customers nothing is, and a shop with thousands of drafts would read every line's taxes for it.
     */
    public static function any(string $taxIds, string $regimeColumn): string
    {
        return '((CAST(:company_left_out AS text[]) <> \'{}\'
                 OR EXISTS (SELECT 1 FROM customer_tax_regime lr WHERE lr.id = '.$regimeColumn.' AND lr.excluded_families <> \'[]\'))
                AND EXISTS (SELECT 1 FROM ('.$taxIds.') lo JOIN tax_component lt ON lt.id = lo.tax_component_id WHERE '.self::leftOut('lt.family', $regimeColumn).'))';
    }

    /** The codes of the taxes left out, in order and each once, as the refusal at issue names each. */
    public static function codes(string $taxIds, string $regimeColumn): string
    {
        return '(SELECT string_agg(DISTINCT lt.code, \', \' ORDER BY lt.code) FROM ('.$taxIds.') lo JOIN tax_component lt ON lt.id = lo.tax_component_id WHERE '.self::leftOut('lt.family', $regimeColumn).')';
    }

    /** @return array{company_left_out: string} the families the company's own VAT regime leaves out */
    public function parameters(Company $company): array
    {
        $families = \array_map(static fn ($family): string => $family->value, $this->excluded->companyRegime($company)->excludedFamilies ?? []);

        return ['company_left_out' => '{'.implode(',', $families).'}'];
    }

    private static function leftOut(string $family, string $regimeColumn): string
    {
        return '('.$family.' = ANY(CAST(:company_left_out AS text[]))
                 OR EXISTS (SELECT 1 FROM customer_tax_regime lr WHERE lr.id = '.$regimeColumn.' AND lr.excluded_families @> jsonb_build_array('.$family.')))';
    }
}
