<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Inventory;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Inventory\Domain\Model\StockLot;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261226114500;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/** A release kept as the company's clock read is put back to the moment it was, summer and winter, and undone by the way down. */
final class LotReleaseMomentMigrationTest extends KernelTestCase
{
    public function testEachReleaseIsPutBackByItsOwnCompanysZone(): void
    {
        self::bootKernel();
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $this->released($connection, 'TN', 'TND', 'Africa/Tunis', ['TUNIS' => '2026-09-23 23:30:00']);
        $this->released($connection, 'FR', 'EUR', 'Europe/Paris', ['SUMMER' => '2026-07-01 10:00:00', 'WINTER' => '2026-01-10 00:30:00', 'NEVER' => null]);
        $before = self::moments($connection);

        $this->migrate('up', $connection);
        self::assertSame(['NEVER' => null, 'SUMMER' => '2026-07-01 08:00:00', 'TUNIS' => '2026-09-23 22:30:00', 'WINTER' => '2026-01-09 23:30:00'], self::moments($connection));

        $this->migrate('down', $connection);
        self::assertSame($before, self::moments($connection));
    }

    /** @param array<string, string|null> $lots the moment each was written with, by code */
    private function released(Connection $connection, string $country, string $currency, string $zone, array $lots): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $company = new Company('Acme '.$country, $country, $currency, 'fr', $zone, new \DateTimeImmutable());
        $em->persist($company);
        $em->flush();
        static::getContainer()->get(ProvisionCompany::class)->handle($company);
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $company->getId());
        self::assertNotNull($unit);
        $glue = Product::create($company, 'COLLE', new ProductDetails('Colle', null, ProductKind::Goods, '1'), $unit, null, [], new \DateTimeImmutable('2026-01-01'));
        $glue->track(ProductTracking::Lot, new \DateTimeImmutable('2026-01-01'));
        $em->persist($glue);
        foreach (array_keys($lots) as $code) {
            $em->persist(StockLot::open($glue, $code, new \DateTimeImmutable('2025-12-31'), new \DateTimeImmutable('2026-01-01')));
        }
        $em->flush();
        foreach (array_filter($lots) as $code => $moment) {
            $connection->executeStatement('UPDATE stock_lot SET released_at = ?, released_by = ? WHERE code = ?', [$moment, Uuid::v7()->toRfc4122(), $code]);
        }
    }

    /** @return array<mixed> */
    private static function moments(Connection $connection): array
    {
        return $connection->fetchAllKeyValue('SELECT code, released_at::text FROM stock_lot ORDER BY code');
    }

    private function migrate(string $way, Connection $connection): void
    {
        // Doctrine loads migrations from their directory, not the autoloader.
        require_once \dirname(__DIR__, 3).'/migrations/Version20261226114500.php';
        $migration = new Version20261226114500($connection, new NullLogger());
        'up' === $way ? $migration->up(new Schema()) : $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }
}
