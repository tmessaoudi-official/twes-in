<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Module\Expenses\Infrastructure\ApiPlatform\Resource\ExpenseVendorPickResource;
use App\Module\Expenses\Infrastructure\ApiPlatform\Security\ExpensePermission;
use App\Module\Vendors\Application\PickVendors;
use App\Module\Vendors\Infrastructure\Module\VendorsModule;
use App\ModuleRegistry\Application\ModuleStates;
use App\Shared\Infrastructure\ApiPlatform\Payload\AskedIds;
use App\Shared\Infrastructure\ApiPlatform\Payload\Paging;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A few vendors for the expense form's picker, under the expense's own permission (see the resource beside this).
 *
 * @implements ProviderInterface<ExpenseVendorPickResource>
 */
final readonly class ExpenseVendorPickProvider implements ProviderInterface
{
    public function __construct(private CompanyGuard $guard, private PickVendors $vendors, private ModuleStates $modules, private AskedIds $asked)
    {
    }

    /** @return list<ExpenseVendorPickResource> */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), ExpensePermission::READ);
        // Expenses stand without Vendors; while it is off there is no vendor to pick, as there is no vendor book.
        if (!$this->modules->isEnabled($company->getId(), VendorsModule::KEY)) {
            throw new NotFoundHttpException('No such company.');
        }

        $ids = $this->asked->of($operation);

        return \array_map(ExpenseVendorPickResource::of(...), [] === $ids
            ? $this->vendors->matching($company, Paging::text($operation) ?? '')
            : $this->vendors->byIds($company, $ids));
    }
}
