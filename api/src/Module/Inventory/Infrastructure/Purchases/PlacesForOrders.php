<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Purchases;

use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Repository\ProductHomeLocationRepository;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Module\Purchases\Application\ReceivingPlace;
use App\Module\Purchases\Application\ReceivingPlaces;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * Answers the purchases module's `ReceivingPlaces` port out of this module's places and the products' homes. The places
 * are read as the location screens read them, so an establishment whose stock nobody opened yet is given its default
 * place here too: a first receipt is the first time a new shop's stock is needed.
 */
final readonly class PlacesForOrders implements ReceivingPlaces
{
    public function __construct(private ManageStockLocations $locations, private ProductHomeLocationRepository $homes, private ProductRepository $products)
    {
    }

    public function placesOf(Company $company, Uuid $establishmentId): array
    {
        $places = array_filter(
            $this->locations->list($company),
            static fn (StockLocation $location): bool => $location->getEstablishment()->getId()->equals($establishmentId),
        );

        return array_values(\array_map(static fn (StockLocation $location): ReceivingPlace => new ReceivingPlace(
            $location->getId(),
            $location->getParent()?->getId(),
            $location->getCode(),
            $location->getName(),
            $location->isDefault(),
        ), $places));
    }

    public function homesOf(Company $company, Uuid $establishmentId, array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }
        // A sent order keeps naming a product merged away, whose goods come in as the one kept: they go to that one's home.
        $kept = [];
        foreach ($this->products->ofIdsInCompany($productIds, $company->getId()) as $product) {
            $kept[$product->getId()->toRfc4122()] = $product->standingFor();
        }
        $homes = $this->homes->ofProducts(array_values(\array_map(static fn (Product $product): Uuid => $product->getId(), $kept)), $company->getId());
        $found = [];
        foreach ($kept as $asked => $product) {
            foreach ($homes[$product->getId()->toRfc4122()] ?? [] as $home) {
                if ($home->getEstablishment()->getId()->equals($establishmentId)) {
                    $found[$asked] = $home->getLocation()->getId();
                    break;
                }
            }
        }

        return $found;
    }
}
