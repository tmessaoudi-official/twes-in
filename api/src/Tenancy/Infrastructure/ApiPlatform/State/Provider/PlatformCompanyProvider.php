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
use App\Tenancy\Application\Approval\PlatformCompanies;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Resource\PlatformCompanyResource;

/**
 * One company as the list says it, for a sheet opened by its address: the page of the list on screen may not hold it.
 *
 * @implements ProviderInterface<PlatformCompanyResource>
 */
final readonly class PlatformCompanyProvider implements ProviderInterface
{
    public function __construct(private PlatformCompanies $companies, private CompanyStandings $standings)
    {
    }

    /** Null, answered 404, for a company that is gone or a visitor's sandbox, which the list leaves out too. */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?PlatformCompanyResource
    {
        $companyId = CompanyPath::identifier($uriVariables, 'companyId');
        $view = $this->companies->ofId($companyId);

        return null === $view ? null : PlatformCompanyResource::of($view, $this->standings->of($companyId));
    }
}
