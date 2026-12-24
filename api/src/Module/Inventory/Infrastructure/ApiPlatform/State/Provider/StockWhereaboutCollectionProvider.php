<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Module\Inventory\Application\StockMap\FindOnMap;
use App\Module\Inventory\Infrastructure\ApiPlatform\Resource\StockWhereaboutResource;
use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Shared\Infrastructure\ApiPlatform\Payload\AskedIds;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;

/**
 * A product of no company of ours has no stock of ours either, so it is answered as found nowhere rather than 404:
 * what is asked is where, not whether it exists. A product named twice is answered once, and one merged away, under the
 * id asked, where the goods of the product kept are.
 *
 * @implements ProviderInterface<StockWhereaboutResource>
 */
final readonly class StockWhereaboutCollectionProvider implements ProviderInterface
{
    public function __construct(private FindOnMap $map, private ProductRepository $products, private CompanyGuard $guard, private AskedIds $asked)
    {
    }

    /** @return list<StockWhereaboutResource> */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), StockPermission::READ);
        // Every product named is answered, up to what one question may name, more refused with the limit.
        $asked = $this->asked->of($operation, 'productId');
        $products = [];
        foreach ($this->products->ofIdsInCompany($asked, $company->getId()) as $product) {
            $products[$product->getId()->toRfc4122()] = $product;
        }
        // In the order asked, each once: a note naming one product on two lines finds it once. A note validated before a
        // merge keeps naming the product merged away, whose goods are the kept one's.
        $standing = [];
        foreach ($asked as $id) {
            $key = $id->toRfc4122();
            if (isset($products[$key])) {
                $standing[$key] = $products[$key]->standingFor()->getId();
            }
        }
        $kept = [];
        foreach ($standing as $id) {
            $kept[$id->toRfc4122()] = $id;
        }
        $found = $this->map->of($company, array_values($kept));

        $rows = [];
        foreach ($standing as $productId => $id) {
            foreach ($found[$id->toRfc4122()] ?? [] as $holding) {
                $rows[] = StockWhereaboutResource::of($holding, $products[$productId]);
            }
        }

        return $rows;
    }
}
