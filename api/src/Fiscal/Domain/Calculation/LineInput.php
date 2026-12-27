<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Domain\Calculation;

final readonly class LineInput
{
    /**
     * @param string                $unitPrice      net of tax or tax-inclusive, as the document's basis says; never negative
     * @param string|null           $discountRate   a percentage, as typed; it reduces the tax base
     * @param list<TaxInput>        $taxes          the line's percentage taxes, in the order they are printed
     * @param bool                  $deduction      what a deposit invoice already invoiced, subtracted here with its taxes
     * @param array<string, string> $deductedTaxes  on a deduction, what the deposit charged of each of its taxes, by code
     * @param string|null           $discountAmount the line's whole discount as an amount, in place of a rate; never negative
     * @param string|null           $netLeft        what the line comes to net of tax on the correction completing the line it
     *                                              credits, in place of rounding its own share; never negative
     */
    public function __construct(
        public string $quantity,
        public string $unitPrice,
        public ?string $discountRate = null,
        public array $taxes = [],
        public bool $deduction = false,
        public array $deductedTaxes = [],
        public ?string $discountAmount = null,
        public ?string $netLeft = null,
    ) {
    }
}
