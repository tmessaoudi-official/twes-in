<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Module\Invoices\Infrastructure\ApiPlatform\Resource\InvoiceProductPickResource;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\InvoicePermission;
use App\Module\Products\Application\PickProducts;
use App\Shared\Infrastructure\ApiPlatform\Payload\AskedIds;
use App\Shared\Infrastructure\ApiPlatform\Payload\Paging;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;

/**
 * A few products for the invoice form's picker, under the invoice's own permission (see the resource beside this).
 *
 * @implements ProviderInterface<InvoiceProductPickResource>
 */
final readonly class InvoiceProductPickProvider implements ProviderInterface
{
    public function __construct(private CompanyGuard $guard, private PickProducts $products, private AskedIds $asked)
    {
    }

    /** @return list<InvoiceProductPickResource> */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), InvoicePermission::READ);

        $ids = $this->asked->of($operation);

        return \array_map(InvoiceProductPickResource::of(...), [] === $ids
            ? $this->products->matching($company, Paging::text($operation) ?? '')
            : $this->products->byIds($company, $ids));
    }
}
