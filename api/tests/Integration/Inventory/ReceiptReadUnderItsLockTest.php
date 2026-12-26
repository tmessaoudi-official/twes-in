<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Inventory;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Inventory\Application\Reversal\TakeBackStockMovement;
use App\Module\Inventory\Domain\Exception\StockMovementCostKnown;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tests\Support\WritesInATransaction;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A receipt left « à compléter » is read before its stock is held, and another person may enter its cost while this one
 * waits for that lock. The other's write is made here in SQL, behind the receipt this one already read, as the database
 * holds it once the lock is given.
 */
final class ReceiptReadUnderItsLockTest extends KernelTestCase
{
    use WritesInATransaction;

    private Company $company;
    private StockMovement $receipt;

    protected function setUp(): void
    {
        self::bootKernel();
        $now = new \DateTimeImmutable('2026-09-01 10:00');
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', $now);
        $this->em()->persist($this->company);
        $this->em()->flush();
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $product = Product::create($this->company, 'PER-08', new ProductDetails('Perceuse', null, ProductKind::Goods, '10', '5'), $piece, null, [], $now);
        $this->em()->persist($product);
        $this->em()->flush();
        $shop = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId())[0];
        $this->receipt = StockMovement::receipt($product, static::getContainer()->get(ManageStockLocations::class)->defaultOf($shop), '10', null, $now, unitCost: null, costToComplete: true);
        self::inATransaction(fn () => static::getContainer()->get(StockMovementRepository::class)->save($this->receipt));
        self::assertSame('5.0000', $this->receipt->getUnitCost(), 'worth the product cost until its own is entered');
        $this->em()->getConnection()->executeStatement('UPDATE stock_movement SET unit_cost = 8, cost_typed = true, cost_to_complete = false WHERE id = ?', [$this->receipt->getId()->toRfc4122()]);
    }

    public function testACostSomebodyElseEnteredMeanwhileIsNotEnteredAgain(): void
    {
        try {
            static::getContainer()->get(KeepStock::class)->enterCost($this->company, $this->receipt->getId(), '12', null, null);
            self::fail('the cost was entered a second time');
        } catch (StockMovementCostKnown $refused) {
            self::assertSame('receipt_cost_known', $refused->reason);
        }

        self::assertSame('8.0000', $this->em()->getConnection()->fetchOne('SELECT unit_cost FROM stock_movement WHERE id = ?', [$this->receipt->getId()->toRfc4122()]));
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM stock_movement WHERE company_id = ?', [$this->company->getId()->toRfc4122()]), 'nor is anything booked to the cost of sales');
    }

    public function testAReceiptIsTakenBackAtTheCostEnteredMeanwhile(): void
    {
        $reversal = static::getContainer()->get(TakeBackStockMovement::class)->takeBack($this->company, $this->receipt->getId(), null, true);

        self::assertSame(['-10.000', '8.0000'], [$reversal->getQuantity(), $reversal->getUnitCost()], 'what came in at 8 leaves at 8, so nothing is left worth something');
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
