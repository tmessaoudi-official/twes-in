<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Inventory;

use App\Audit\Application\AuditTrail;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Repository\StockLocationRepository;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Shared\Application\RecordVersions;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tests\Functional\ApiTestCase;
use Psr\Clock\ClockInterface;

/**
 * An establishment's main place is made by the first read that asks for it, and a page asks for the places several
 * times at once: the read that comes second takes the place the first made, and is never refused for it.
 */
final class MainPlaceStartedOnceTest extends ApiTestCase
{
    public function testTwoFirstReadsAtOnceStartOneMainPlace(): void
    {
        $company = $this->createCompany('Acme');
        $container = static::getContainer();
        $shop = Establishment::create($company, '000', 'Boutique', true, self::heldNow());
        $this->em()->persist($shop);
        $this->em()->flush();
        self::assertNull($container->get(StockLocationRepository::class)->defaultOf($shop->getId()));
        // The clock is read between finding no main place and starting one: that is where the other read starts its own.
        $clock = new class($container->get(ManageStockLocations::class), $shop, self::heldNow()) implements ClockInterface {
            public ?StockLocation $others = null;

            public function __construct(private readonly ManageStockLocations $other, private readonly Establishment $shop, private readonly \DateTimeImmutable $now)
            {
            }

            public function now(): \DateTimeImmutable
            {
                $this->others = $this->other->defaultOf($this->shop);

                return $this->now;
            }
        };

        $mine = new ManageStockLocations(
            $container->get(StockLocationRepository::class),
            $container->get(StockMovementRepository::class),
            $container->get(EstablishmentRepository::class),
            $container->get(AuditTrail::class),
            $clock,
            $container->get(Transactions::class),
            $container->get(RecordVersions::class),
        )->list($company);

        self::assertTrue($this->em()->isOpen(), 'the read goes on with its own unit of work');
        self::assertNotNull($clock->others);
        self::assertSame([$clock->others->getId()->toRfc4122()], \array_map(static fn (StockLocation $place): string => $place->getId()->toRfc4122(), $mine));
        $this->em()->refresh($mine[0]);
        self::assertTrue($mine[0]->isDefault());
        self::assertSame($shop->getCode(), $mine[0]->getCode());
        self::assertSame($shop->getName(), $mine[0]->getName());
        self::assertSame(1, $mine[0]->getVersion());
    }
}
