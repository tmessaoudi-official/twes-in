<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use App\Fiscal\Application\CurrencyScales;
use App\Module\Expenses\Application\ManageExpenses;
use App\Module\Expenses\Domain\Model\Expense;
use App\Module\Expenses\Domain\ValueObject\ExpenseSearch;
use App\Module\Expenses\Infrastructure\ApiPlatform\Payload\ExpenseSearchReader;
use App\Module\Expenses\Infrastructure\ApiPlatform\Resource\ExpenseResource;
use App\Module\Expenses\Infrastructure\ApiPlatform\Security\ExpensePermission;
use App\Shared\Infrastructure\ApiPlatform\Payload\Paging;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;

/**
 * One page of a company's expenses, searched, narrowed and sorted in the database (docs/SPEC.md § 7, lists at scale).
 * How many files rest on a row is counted for the page alone, so what the list costs does not grow with the ledger.
 *
 * @implements ProviderInterface<ExpenseResource>
 */
final readonly class ExpenseCollectionProvider implements ProviderInterface
{
    public function __construct(
        private ManageExpenses $manage,
        private CurrencyScales $scales,
        private CompanyGuard $guard,
        private Paging $paging,
    ) {
    }

    /** @return TraversablePaginator<ExpenseResource> */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), ExpensePermission::READ);
        $scale = $this->scales->of($company->getCurrency());
        // Read once: the rows name each vendor, and sort by it, as the company's screens name a vendor merged away.
        $recorded = $this->manage->namesVendorAsRecorded($company);
        $search = ExpenseSearchReader::read(Paging::parameters($context), Paging::text($operation), Paging::order($operation, ExpenseSearch::SORTS))->withVendorAsRecorded($recorded);

        $page = $this->manage->search($company, $search, $this->paging->request($operation, $context));
        $attached = $this->manage->attachmentCounts($company, $page->items);
        $lateBefore = $this->manage->lateBefore($company);

        return $this->paging->paginator(
            $page,
            static fn (Expense $expense) => ExpenseResource::of($expense, $scale, $attached[$expense->getId()->toRfc4122()] ?? 0, $lateBefore, vendorAsRecorded: $recorded),
        );
    }
}
