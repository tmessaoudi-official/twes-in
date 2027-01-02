<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Repository\StockLocationRepository;
use App\Module\Inventory\Domain\ValueObject\StockLevel;
use App\Module\Inventory\Domain\ValueObject\StockLevelSearch;
use App\Module\Inventory\Infrastructure\ApiPlatform\Payload\StockLevelSearchReader;
use App\Module\Inventory\Infrastructure\ApiPlatform\Resource\StockLevelResource;
use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Repository\ProductPhotoRepository;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Shared\Infrastructure\ApiPlatform\Payload\Paging;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * One page of the stock a company holds, grouped, searched, narrowed and sorted in the database (docs/SPEC.md § 7,
 * lists at scale). The products and locations a row names are read for that page alone, so the list no longer loads
 * every product and every location of the company to show twenty-five rows; the main photos too, in one read.
 *
 * @implements ProviderInterface<StockLevelResource>
 */
final readonly class StockLevelCollectionProvider implements ProviderInterface
{
    public function __construct(
        private KeepStock $stock,
        private ProductRepository $products,
        private ProductPhotoRepository $photos,
        private StockLocationRepository $locations,
        private CompanyGuard $guard,
        private Paging $paging,
        private ClockInterface $clock,
    ) {
    }

    /** @return TraversablePaginator<StockLevelResource> */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), StockPermission::READ);
        $search = StockLevelSearchReader::read(Paging::parameters($context), Paging::text($operation), Paging::order($operation, StockLevelSearch::SORTS), $company, $this->clock->now());
        $page = $this->stock->searchLevels($company, $search, $this->paging->request($operation, $context));

        $productIds = \array_map(static fn (StockLevel $level): Uuid => $level->productId, $page->items);
        $products = [];
        foreach ($this->products->ofIdsInCompany($productIds, $company->getId()) as $product) {
            $products[$product->getId()->toRfc4122()] = $product;
        }
        $photos = $this->photos->mainPhotoIdsOf($company->getId(), $productIds);
        $locations = [];
        foreach ($this->locations->ofIdsInCompany(\array_map(static fn (StockLevel $level): Uuid => $level->locationId, $page->items), $company->getId()) as $location) {
            $locations[$location->getId()->toRfc4122()] = $location;
        }

        return $this->paging->paginator(
            $page,
            static fn (StockLevel $level): StockLevelResource => self::row(
                $level,
                $products[$level->productId->toRfc4122()] ?? null,
                $locations[$level->locationId->toRfc4122()] ?? null,
                $photos[$level->productId->toRfc4122()] ?? null,
            ),
        );
    }

    /**
     * A row names what it holds even when the product or the location has since gone: the grouping found movements of
     * them, so leaving the row out would make a stock disappear rather than say whose it is.
     */
    private static function row(StockLevel $level, ?Product $product, ?StockLocation $location, ?string $mainPhotoId): StockLevelResource
    {
        $row = new StockLevelResource();
        $row->productId = $level->productId->toRfc4122();
        $row->productReference = $product?->getReference() ?? '';
        $row->productName = $product?->getDetails()->name ?? '';
        $row->unitCode = $product?->getUnit()->getCode() ?? '';
        $row->unitName = $product?->getUnit()->getName() ?? '';
        $row->unitDecimals = $product?->getUnit()->getDecimals() ?? $row->unitDecimals;
        $row->locationId = $level->locationId->toRfc4122();
        $row->locationCode = $location?->getCode() ?? '';
        $row->locationName = $location?->getName() ?? '';
        $row->establishmentId = $location?->getEstablishment()->getId()->toRfc4122() ?? '';
        $row->quantity = $level->quantity;
        $row->lotId = $level->lotId?->toRfc4122();
        $row->lotCode = $level->lotCode;
        $row->lotExpiresOn = $level->lotExpiresOn;
        $row->lotReleased = $level->lotReleased;
        $row->mainPhotoId = $mainPhotoId;
        $row->id = $row->productId.':'.$row->locationId.(null === $row->lotId ? '' : ':'.$row->lotId);

        return $row;
    }
}
