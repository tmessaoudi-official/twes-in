<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Tenancy\Application\Role\ManageRoles;
use App\Tenancy\Application\Role\RoleView;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Resource\CompanyProfileResource;
use App\Tenancy\Infrastructure\ApiPlatform\Resource\RoleResource;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use App\Tenancy\Infrastructure\ApiPlatform\Security\MemberPermission;

/** @implements ProviderInterface<RoleResource> */
final readonly class RoleCollectionProvider implements ProviderInterface
{
    public function __construct(private ManageRoles $roles, private CompanyGuard $guard)
    {
    }

    /** @return list<RoleResource> */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        // Read by the roles page, under the settings' right, and by the members page, whose invitation form and role
        // dialog offer what each role's `grantable` says this reader may give, under the team's.
        $company = $this->guard->companyForActingUnderAny(CompanyPath::identifier($uriVariables, 'companyId'), [CompanyProfileResource::WRITE_PERMISSION, MemberPermission::WRITE]);

        return \array_map(static fn (RoleView $view) => RoleResource::of($view), $this->roles->list($company, $this->guard->account()->getId()));
    }
}
