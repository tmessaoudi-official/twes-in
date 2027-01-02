<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Inventory;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tests\Support\WritesInATransaction;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261224052500;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * An import's undo written before it named the movement it takes back is given it: the latest the same goods came in by,
 * or were counted by, with a file before it; a restore is given its undo's, and what a credit note takes back is left.
 */
final class ImportUndoNamesItsMovementMigrationTest extends KernelTestCase
{
    use WritesInATransaction;

    private Product $drill;
    private StockLocation $shelf;

    public function testAnUndoAndItsRestoreAreGivenTheMovementTheFileWrote(): void
    {
        $typed = $this->receipt('10', '5', '10:00', null);
        $first = $this->receipt('10', '5', '10:01', Uuid::v7());
        $dearer = $this->receipt('10', '7', '10:02', Uuid::v7());
        $second = $this->receipt('10', '5', '10:03', Uuid::v7());
        $undo = $this->save(StockMovement::reversal($second, StockMovement::SOURCE_IMPORT_UNDO, Uuid::v7(), null, $this->at('10:04')));
        $redo = $this->save(StockMovement::reversal($undo, StockMovement::SOURCE_IMPORT_REDO, $undo->getSourceId() ?? Uuid::v7(), null, $this->at('10:05')));
        $later = $this->receipt('10', '5', '10:06', Uuid::v7());
        $connection = $this->em()->getConnection();
        $connection->executeStatement('UPDATE stock_movement SET reverses_source_id = NULL');

        $this->migrate();

        $second = $second->getId()->toRfc4122();
        self::assertSame(
            [$second, $second, null, null, null, null],
            \array_map(static fn (StockMovement $movement): mixed => $connection->fetchOne('SELECT reverses_source_id FROM stock_movement WHERE id = ?', [$movement->getId()->toRfc4122()]), [$undo, $redo, $typed, $first, $dearer, $later]),
        );
    }

    public function testTwoFilesOfTheSameGoodsUndoneInTurnEachHaveTheirOwnMovement(): void
    {
        $first = $this->receipt('10', '5', '10:00', Uuid::v7());
        $second = $this->receipt('10', '5', '10:01', Uuid::v7());
        $undos = [];
        foreach ([[$second, '10:02'], [$first, '10:04']] as [$movement, $time]) {
            $undos[] = $this->save(StockMovement::reversal($movement, StockMovement::SOURCE_IMPORT_UNDO, Uuid::v7(), null, $this->at($time)));
        }
        $back = $this->save(StockMovement::reversal($undos[1], StockMovement::SOURCE_IMPORT_REDO, $undos[1]->getSourceId() ?? Uuid::v7(), null, $this->at('10:05')));
        $again = $this->save(StockMovement::reversal($first, StockMovement::SOURCE_IMPORT_UNDO, Uuid::v7(), null, $this->at('10:06')));
        $connection = $this->em()->getConnection();
        $connection->executeStatement('UPDATE stock_movement SET reverses_source_id = NULL');

        $this->migrate();

        [$first, $second] = [$first->getId()->toRfc4122(), $second->getId()->toRfc4122()];
        self::assertSame(
            [$second, $first, $first, $first],
            \array_map(static fn (StockMovement $movement): mixed => $connection->fetchOne('SELECT reverses_source_id FROM stock_movement WHERE id = ?', [$movement->getId()->toRfc4122()]), [...$undos, $back, $again]),
        );
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->em()->persist($company);
        $this->em()->flush();
        static::getContainer()->get(ProvisionCompany::class)->handle($company);
        $this->shelf = static::getContainer()->get(ManageStockLocations::class)->defaultOf(static::getContainer()->get(EstablishmentRepository::class)->ofCompany($company->getId())[0]);
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $company->getId());
        self::assertNotNull($unit);
        $this->drill = Product::create($company, 'PER-08', new ProductDetails('Perceuse', null, ProductKind::Goods, '1'), $unit, null, [], new \DateTimeImmutable('2026-01-01'));
        $this->em()->persist($this->drill);
        $this->em()->flush();
    }

    private function receipt(string $quantity, string $cost, string $time, ?Uuid $runId): StockMovement
    {
        $receipt = StockMovement::receipt($this->drill, $this->shelf, $quantity, null, $this->at($time), unitCost: $cost);
        if (null !== $runId) {
            $receipt->importedBy($runId);
        }

        return $this->save($receipt);
    }

    private function save(StockMovement $movement): StockMovement
    {
        $this->em()->persist($movement);
        self::inATransaction(fn () => $this->em()->flush());

        return $movement;
    }

    private function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable("2026-09-01 $time", new \DateTimeZone('UTC'));
    }

    private function migrate(): void
    {
        // Doctrine loads migrations from their directory, not the autoloader.
        require_once \dirname(__DIR__, 3).'/migrations/Version20261224052500.php';
        $connection = $this->em()->getConnection();
        $migration = new Version20261224052500($connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            self::assertSame([], $query->getParameters());
            $connection->executeStatement($query->getStatement());
        }
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
