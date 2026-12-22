<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Closing;

use App\Tenancy\Application\Company\CompanyNotFound;
use App\Tenancy\Domain\Exception\PeriodClosed;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\CompanyRepository;

/**
 * Whether a company's books still take what is dated on a day, asked by every write that dates something in them. The
 * company a request holds was read when it arrived and says nothing of a closing made since, so the closing day is read
 * again here and kept from moving until the write's transaction ends: books that close wait for what is being written, and
 * what comes after them is refused. Writers never wait for each other. A write asks once it holds its own record, so all
 * of them take the two locks in one order.
 */
final readonly class OpenBooks
{
    public function __construct(private CompanyRepository $companies)
    {
    }

    /** @throws PeriodClosed when the day is on or before the last closed day */
    public function admit(Company $company, \DateTimeImmutable $day): void
    {
        $held = $this->companies->sharedOfId($company->getId()) ?? throw new CompanyNotFound('No such company.');
        $held->assertOpenOn($day);
    }
}
