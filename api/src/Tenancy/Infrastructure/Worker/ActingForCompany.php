<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Worker;

use App\Shared\Infrastructure\Doctrine\CompanyFilter;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\CompanyRepository;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyActing;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Work the worker does for a person in a company, as the guard lets a request do it: the person judged again when the
 * work runs (still a member whose role grants it, the company still open to it, its subscription still allowing it),
 * then every query scoped to that company alone by the company filter, as a request acting for it is.
 *
 * One worker process runs one message after another, for every company: the filter is turned off again however the work
 * ends, so the next message is never read through this company, nor a system listener kept from the rows it needs.
 */
final readonly class ActingForCompany
{
    public function __construct(
        private CompanyRepository $companies,
        private CompanyActing $acting,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(Company): T $work
     *
     * @return T
     *
     * @throws NoLongerActing when the person may no longer do it there
     */
    public function run(Uuid $companyId, Uuid $accountId, string $permission, callable $work): mixed
    {
        $company = $this->companies->ofId($companyId);
        if (null === $company || !$this->acting->roleGrants($company, $accountId, $permission)) {
            throw new NoLongerActing(NoLongerActing::NOT_A_MEMBER);
        }
        $refusal = $this->acting->refusal($company, $permission);
        if (null !== $refusal) {
            throw new NoLongerActing($refusal);
        }

        $filters = $this->entityManager->getFilters();
        if ($filters->isEnabled(CompanyFilter::NAME)) {
            // Left on by work before this one: what it would scope is not this company's to say.
            throw new \LogicException('The company filter is already on: work for a company never nests.');
        }
        $filters->enable(CompanyFilter::NAME)->setParameter(CompanyFilter::COMPANY, $company->getId()->toRfc4122());
        try {
            return $work($company);
        } finally {
            $filters->disable(CompanyFilter::NAME);
        }
    }
}
