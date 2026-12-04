<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Shared\Application\ShortSales\LineInAnotherUnit;
use App\Shared\Application\ShortSales\SaleStock;
use App\Shared\Application\ShortSales\Shortfall;
use App\Shared\Application\ShortSales\ShortSaleConsent;
use App\Shared\Application\ShortSales\ShortSaleRule;
use App\Shared\Application\ShortSales\SoldDocument;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/** The stock's answer where a test is about anything else: every sale allowed, as by default. */
final readonly class AllowingSaleStock implements SaleStock
{
    public function inAnotherUnit(Company $company, array $lines): ?LineInAnotherUnit
    {
        return null;
    }

    public function shortfall(Company $company, Uuid $establishmentId, ?Uuid $roleId, array $lines): Shortfall
    {
        return new Shortfall(ShortSaleRule::Allow);
    }

    /** Allowed, nothing is taken inside the transaction: the stock moves once the document is committed. */
    public function takeOut(Company $company, Uuid $establishmentId, ShortSaleConsent $consent, SoldDocument $document, array $lines): void
    {
    }
}
