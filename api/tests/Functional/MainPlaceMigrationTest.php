<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Inventory\Domain\Model\ProductHomeLocation;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261224033000;
use Psr\Log\NullLogger;

/** A product left with two main places, or with none, by a merge or a delete of before has one again: the first in order. */
final class MainPlaceMigrationTest extends ApiTestCase
{
    public function testEachProductHasOneMainPlaceInEachEstablishment(): void
    {
        $company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($company);
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $company->getId());
        self::assertNotNull($unit);
        $shop = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($company->getId())[0];
        $depot = Establishment::create($company, 'DEP', 'Dépôt', false, self::heldNow());
        $this->em()->persist($depot);
        $this->em()->persist($inShop = StockLocation::defaultOf($shop, self::heldNow()));
        $this->em()->persist($inDepot = StockLocation::defaultOf($depot, self::heldNow()));
        $places = [];
        foreach (['A' => $inShop, 'B' => $inShop, 'C' => $inShop, 'D' => $inDepot] as $code => $within) {
            $this->em()->persist($places[$code] = StockLocation::create($within->getEstablishment(), $within, StockLocationKind::Zone, $code, $code, self::heldNow()));
        }
        foreach (['twice' => ['A' => 0, 'B' => 0, 'C' => 1, 'D' => 0], 'none' => ['B' => 1, 'C' => 2, 'D' => 1], 'right' => ['C' => 0, 'A' => 1]] as $reference => $homes) {
            $product = Product::create($company, $reference, new ProductDetails($reference, null, ProductKind::Goods, '10'), $unit, null, [], self::heldNow());
            $this->em()->persist($product);
            foreach ($homes as $code => $position) {
                $this->em()->persist(ProductHomeLocation::at($product, $places[$code], $position, self::heldNow()));
            }
        }
        $this->em()->flush();

        $this->migrate();

        self::assertSame(['none' => 'B0 C1 D0', 'right' => 'A1 C0', 'twice' => 'A0 B1 C2 D0'], $this->em()->getConnection()->fetchAllKeyValue(
            "SELECT p.reference, string_agg(l.code || h.position, ' ' ORDER BY l.code) FROM product_home_location h JOIN product p ON p.id = h.product_id JOIN stock_location l ON l.id = h.location_id WHERE h.company_id = ? GROUP BY p.reference ORDER BY p.reference",
            [$company->getId()->toRfc4122()],
        ));
    }

    private function migrate(): void
    {
        // Doctrine loads migrations from their directory, not the autoloader.
        require_once \dirname(__DIR__, 2).'/migrations/Version20261224033000.php';
        $connection = $this->em()->getConnection();
        $migration = new Version20261224033000($connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            self::assertSame([], $query->getParameters());
            $connection->executeStatement($query->getStatement());
        }
    }
}
