<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Module\Expenses\Application\ManageExpenseCategories;
use App\Module\Expenses\Domain\Exception\InvalidExpense;
use App\Module\Expenses\Domain\Model\ExpenseCategory;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Inventory\Domain\Exception\InvalidStockLocation;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Module\Products\Application\Category\ManageProductCategories;
use App\Module\Products\Domain\Exception\InvalidProductCategory;
use App\Module\Products\Domain\Model\ProductCategory;
use App\Records\Application\RecordStore;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tests\Support\WritesInATransaction;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * A record moved under another of its kind while that other is moved under it: each move alone keeps the tree, and both
 * would leave the two under each other, out of every list read from the top. One move of a company's tree at a time, and
 * the line above the new parent read again once the tree is held, whatever this request had read before.
 */
final class MovesUnderOneAnotherTest extends KernelTestCase
{
    use WritesInATransaction;

    private Company $company;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->kept($this->company);
    }

    public function testAProductCategory(): void
    {
        $now = new \DateTimeImmutable();
        $first = ProductCategory::create($this->company, 'Vis', null, $now);
        $second = ProductCategory::create($this->company, 'Écrous', null, $now);
        $this->kept($first, $second);
        $this->movedMeanwhile('product_category', $second->getId(), $first->getId());

        try {
            static::getContainer()->get(ManageProductCategories::class)->revise($this->company, $first->getId(), 'Vis', $second->getId(), null);
            self::fail('Each would sit under the other.');
        } catch (InvalidProductCategory $refused) {
            self::assertSame('under_itself', $refused->reason);
        }
        static::getContainer()->get(ManageProductCategories::class)->revise($this->company, $second->getId(), 'Écrous', null, null);
        self::assertSame(1, $this->held('product_category'), 'a move that stands holds the tree until it is committed');
    }

    public function testAnExpenseCategory(): void
    {
        $now = new \DateTimeImmutable();
        $first = ExpenseCategory::create($this->company, 'Énergie', null, $now);
        $second = ExpenseCategory::create($this->company, 'Électricité', null, $now);
        $this->kept($first, $second);
        $this->movedMeanwhile('expense_category', $second->getId(), $first->getId());

        try {
            static::getContainer()->get(ManageExpenseCategories::class)->revise($this->company, $first->getId(), 'Énergie', $second->getId(), true, null);
            self::fail('Each would sit under the other.');
        } catch (InvalidExpense $refused) {
            self::assertSame('under_itself', $refused->reason);
        }
        static::getContainer()->get(ManageExpenseCategories::class)->revise($this->company, $second->getId(), 'Électricité', null, true, null);
        self::assertSame(1, $this->held('expense_category'), 'a move that stands holds the tree until it is committed');
    }

    public function testAStockLocation(): void
    {
        $now = new \DateTimeImmutable();
        $main = Establishment::create($this->company, '000', 'Siège', true, $now);
        $site = StockLocation::defaultOf($main, $now);
        $first = StockLocation::create($main, $site, StockLocationKind::Zone, 'Z1', 'Zone 1', $now);
        $second = StockLocation::create($main, $site, StockLocationKind::Zone, 'Z2', 'Zone 2', $now);
        $this->kept($main, $site, $first, $second);
        $this->movedMeanwhile('stock_location', $second->getId(), $first->getId());

        try {
            static::getContainer()->get(ManageStockLocations::class)->revise($this->company, $first->getId(), $second->getId(), StockLocationKind::Zone, 'Z1', 'Zone 1', null);
            self::fail('Each would sit under the other.');
        } catch (InvalidStockLocation $refused) {
            self::assertSame('under_itself', $refused->reason);
        }
        static::getContainer()->get(ManageStockLocations::class)->revise($this->company, $second->getId(), $site->getId(), StockLocationKind::Zone, 'Z2', 'Zone 2', null);
        self::assertSame(1, $this->held('stock_location'), 'a move that stands holds the tree until it is committed');
    }

    /** The records engine, which merges a category into another and puts a deleted one back, holds the same lock. */
    public function testTheRecordsEngineHoldsTheSameTree(): void
    {
        self::inATransaction(fn () => static::getContainer()->get(RecordStore::class)->holdTree($this->company->getId(), 'product_category'));

        self::assertSame(1, $this->held('product_category'));
    }

    /** What another request committed since this one read both. */
    private function movedMeanwhile(string $table, Uuid $moved, Uuid $under): void
    {
        self::assertSame(1, (int) $this->em()->getConnection()->executeStatement("UPDATE $table SET parent_id = ? WHERE id = ?", [$under->toRfc4122(), $moved->toRfc4122()]));
    }

    /** How many times this connection holds the company's tree of that table. */
    private function held(string $table): int
    {
        return Rows::int($this->em()->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM pg_locks l, (SELECT hashtextextended(?, 0) AS k) h WHERE l.locktype = 'advisory' AND l.pid = pg_backend_pid()"
            .' AND l.classid::bigint = ((h.k >> 32) & 4294967295) AND l.objid::bigint = (h.k & 4294967295)',
            ['tree:'.$table.':'.$this->company->getId()->toRfc4122()],
        ));
    }

    private function kept(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
