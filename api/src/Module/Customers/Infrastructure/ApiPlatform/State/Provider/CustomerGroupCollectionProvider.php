<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Customers\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Module\Customers\Application\ManageCustomerGroups;
use App\Module\Customers\Domain\Model\CustomerGroup;
use App\Module\Customers\Infrastructure\ApiPlatform\Resource\CustomerGroupResource;
use App\Module\Customers\Infrastructure\ApiPlatform\Security\CustomerPermission;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;

/** @implements ProviderInterface<CustomerGroupResource> */
final readonly class CustomerGroupCollectionProvider implements ProviderInterface
{
    public function __construct(private ManageCustomerGroups $manage, private CompanyGuard $guard)
    {
    }

    /** @return list<CustomerGroupResource> */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), CustomerPermission::READ);

        return \array_map(fn (CustomerGroup $group) => CustomerGroupResource::of($group, $this->manage->customerCount($group)), $this->manage->list($company));
    }
}
