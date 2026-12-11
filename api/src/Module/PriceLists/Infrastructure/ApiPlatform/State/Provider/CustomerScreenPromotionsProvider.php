<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\PriceLists\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Module\PriceLists\Application\OpenPromotions;
use App\Module\PriceLists\Infrastructure\ApiPlatform\Resource\CustomerScreenPromotionsResource;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Shared\Infrastructure\ApiPlatform\Payload\AskedIds;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Psr\Clock\ClockInterface;

/** @implements ProviderInterface<CustomerScreenPromotionsResource> */
final readonly class CustomerScreenPromotionsProvider implements ProviderInterface
{
    public function __construct(private OpenPromotions $promotions, private CompanyGuard $guard, private ClockInterface $clock, private AskedIds $asked)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): CustomerScreenPromotionsResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), ProductPermission::READ);
        $today = new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone($company->getTimezone()))->format('Y-m-d'));

        $resource = new CustomerScreenPromotionsResource();
        $resource->items = $this->promotions->among($company, $this->asked->of($operation), $today);

        return $resource;
    }
}
