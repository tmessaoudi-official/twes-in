<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Licensing\Application\CompanyStandings;
use App\Licensing\Domain\ValueObject\Access;
use App\Tenancy\Application\Company\CompanySummary;
use App\Tenancy\Application\Company\ListCompaniesOfUser;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Infrastructure\ApiPlatform\Resource\WorkingCompanyResource;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\Uid\Uuid;

/** @implements ProviderInterface<WorkingCompanyResource> */
final readonly class WorkingCompanyProvider implements ProviderInterface
{
    public function __construct(private ListCompaniesOfUser $listCompanies, private CompanyStandings $standings, private CompanyGuard $guard)
    {
    }

    /** @return list<WorkingCompanyResource> */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $companies = $this->listCompanies->for($this->guard->account()->getId());
        $standings = $this->standings->ofCompanies(\array_map(static fn (CompanySummary $summary): Uuid => Uuid::fromString($summary->companyId), $companies));

        return \array_map(
            // A closed company pays for nothing any more, so what its subscription would refuse is not said of it.
            static fn (CompanySummary $summary) => WorkingCompanyResource::of($summary, Company::STATUS_CLOSED === $summary->status || !isset($standings[$summary->companyId]) ? Access::Full : $standings[$summary->companyId]->access),
            $companies,
        );
    }
}
