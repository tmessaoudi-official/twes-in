<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Erasure;

use App\Erasure\Application\DeclaresErasureAct;
use App\Erasure\Application\ErasureActNotUndone;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Model\StockLot;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockLotRepository;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Application\Closing\OpenBooks;
use App\Tenancy\Domain\Exception\PeriodClosed;
use App\Tenancy\Domain\Model\Company;
use BcMath\Number;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * « Stock remis à zéro »: whatever a product holds at a place, lot by lot, is counted to zero, a shortage included, and
 * no movement is taken away. Each count carries the erasure's id, which the undo finds it by. It is written past
 * « Compter »: nobody stood before the shelves, so no product is marked as counted, and what every product lost is
 * said once, by the erasure itself, rather than as one alert and one effect a line.
 *
 * The undo writes each count's opposite, at what the goods left at, rather than count the old figure again: what was
 * sold or received meanwhile stands, and so does its worth.
 */
final readonly class StockResetErasure implements DeclaresErasureAct
{
    public const string PART = 'stock_reset';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private StockMovementRepository $movements,
        private StockLotRepository $lots,
        private OpenBooks $books,
        private ClockInterface $clock,
    ) {
    }

    public function part(): string
    {
        return self::PART;
    }

    public function counted(): string
    {
        return 'products';
    }

    public function live(): string
    {
        return 'stock';
    }

    public function count(Company $company): int
    {
        return self::productsIn($this->held($company));
    }

    public function erase(Company $company, Uuid $erasureId, Uuid $actorUserId): int
    {
        // Goods that first reach a place while this waits for its locks arrived after the reset, and stay.
        $places = $this->held($company);
        $this->hold($places);
        $held = array_values(array_intersect_key($this->held($company), $places));
        if ([] === $held) {
            return 0;
        }
        $now = $this->clock->now();
        $this->movements->save(...\array_map(fn (array $line): StockMovement => StockMovement::countedByErasure(
            $this->named(Product::class, $line['product']),
            $this->named(StockLocation::class, $line['location']),
            $line['quantity'],
            $erasureId,
            $actorUserId,
            $now,
            null === $line['lot'] ? null : $this->named(StockLot::class, $line['lot']),
        ), $held));

        return self::productsIn($held);
    }

    public function undo(Company $company, Uuid $erasureId, Uuid $actorUserId): void
    {
        $counts = $this->movements->ofSource(StockMovement::SOURCE_COUNT, $erasureId, $company->getId());
        if ([] === $counts) {
            return;
        }
        $places = [];
        foreach ($counts as $count) {
            $line = ['product' => $count->getProduct()->getId()->toRfc4122(), 'location' => $count->getLocation()->getId()->toRfc4122(), 'lot' => $count->getLot()?->getId()->toRfc4122()];
            $places[implode(' ', $line)] = [...$line, 'code' => $count->getLot()?->getCode()];
        }
        ksort($places);
        $this->hold($places);
        $day = $counts[0]->getAt()->setTimezone(new \DateTimeZone($company->getTimezone()));
        try {
            $this->books->admit($company, $day);
        } catch (PeriodClosed $closed) {
            throw new ErasureActNotUndone(ErasureActNotUndone::STOCK_PERIOD_CLOSED, 'The day the stock was reset is in closed books.', ['day' => $day->format('Y-m-d')], $closed);
        }
        $now = $this->clock->now();
        $reversals = [];
        foreach ($counts as $count) {
            $this->standsOn($count);
            $reversals[] = StockMovement::erasureTakenBack($count, $actorUserId, $now);
        }
        $this->movements->save(...$reversals);
    }

    /** @throws ErasureActNotUndone */
    private function standsOn(StockMovement $count): void
    {
        $product = $count->getProduct();
        $named = ['reference' => $product->getReference(), 'place' => $count->getLocation()->getCode()];
        if ($product->isMergedAway()) {
            throw new ErasureActNotUndone(ErasureActNotUndone::STOCK_PRODUCT_MERGED, \sprintf('%s was merged into another product since.', $product->getReference()), $named);
        }
        if ($this->countedSince($count)) {
            throw new ErasureActNotUndone(ErasureActNotUndone::STOCK_COUNTED_SINCE, \sprintf('%s was counted at %s since.', $named['reference'], $named['place']), $named);
        }
        $lot = $count->getLot();
        if (null !== $lot && ProductTracking::Serial === $product->getTracking()
            && 1 === new Number($this->movements->onHandOfLot($lot->getId()))->sub($count->getQuantity())->compare(1)) {
            throw new ErasureActNotUndone(ErasureActNotUndone::STOCK_SERIAL_BACK, \sprintf('The serial number %s of %s is in stock again.', $lot->getCode(), $product->getReference()), [...$named, 'serial' => $lot->getCode()]);
        }
    }

    /**
     * Whether the same goods were counted at the same place after the reset, and that count stands. `at` keeps the
     * second only, so one made in the reset's own second is told from one made before it by its id.
     */
    private function countedSince(StockMovement $reset): bool
    {
        return true === $this->entityManager->getConnection()->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM stock_movement c WHERE c.company_id = :company AND c.product_id = :product AND c.location_id = :location'
            .' AND c.lot_id IS NOT DISTINCT FROM :lot AND c.source_type = :count AND (c.at, c.id) > (:at, :id) AND c.source_id IS DISTINCT FROM :erasure'
            .' AND NOT EXISTS (SELECT 1 FROM stock_movement r WHERE r.reverses_movement_id = c.id))',
            [
                'company' => $reset->getCompany()->getId()->toRfc4122(),
                'product' => $reset->getProduct()->getId()->toRfc4122(),
                'location' => $reset->getLocation()->getId()->toRfc4122(),
                'lot' => $reset->getLot()?->getId()->toRfc4122(),
                'count' => StockMovement::SOURCE_COUNT,
                'at' => $reset->getAt(),
                'id' => $reset->getId()->toRfc4122(),
                'erasure' => $reset->getSourceId()?->toRfc4122(),
            ],
            ['at' => Types::DATETIME_IMMUTABLE, 'lot' => Types::GUID, 'id' => Types::GUID, 'erasure' => Types::GUID],
        );
    }

    /**
     * What each product holds at each place, lot by lot, where it is not nothing, in the one order every writer of
     * stock takes its locks in.
     *
     * @return array<string, array{product: string, location: string, lot: ?string, quantity: numeric-string, code: ?string}>
     */
    private function held(Company $company): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT m.product_id, m.location_id, m.lot_id, SUM(m.quantity) AS quantity, MIN(l.code) AS code'
            .' FROM stock_movement m LEFT JOIN stock_lot l ON l.id = m.lot_id'
            .' WHERE m.company_id = :company GROUP BY m.product_id, m.location_id, m.lot_id HAVING SUM(m.quantity) <> 0',
            ['company' => $company->getId()->toRfc4122()],
        );
        $held = [];
        foreach ($rows as $row) {
            $line = ['product' => Rows::text($row['product_id']), 'location' => Rows::text($row['location_id']), 'lot' => Rows::textOrNull($row['lot_id'])];
            $held[implode(' ', $line)] = [...$line, 'quantity' => new Number('0.000')->add(Rows::sum($row['quantity']))->value, 'code' => Rows::textOrNull($row['code'])];
        }
        ksort($held);

        return $held;
    }

    /**
     * Holds every place read until the transaction ends, the lots and serial numbers first and by code, as a receipt
     * takes them.
     *
     * @param array<string, array{product: string, location: string, code: ?string, ...}> $places
     */
    private function hold(array $places): void
    {
        $lots = [];
        foreach ($places as $place) {
            if (null !== $place['code']) {
                $lots[$place['product'].' '.$place['code']] = [Uuid::fromString($place['product']), $place['code']];
            }
        }
        ksort($lots);
        foreach ($lots as [$productId, $code]) {
            $this->lots->lock($productId, $code);
        }
        $locked = [];
        foreach ($places as $place) {
            $key = $place['product'].' '.$place['location'];
            if (!isset($locked[$key])) {
                $this->movements->lockStockOf(Uuid::fromString($place['product']), Uuid::fromString($place['location']));
                $locked[$key] = true;
            }
        }
    }

    /** @param array<array-key, array{product: string, ...}> $lines */
    private static function productsIn(array $lines): int
    {
        return \count(array_unique(array_column($lines, 'product')));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function named(string $class, string $id): object
    {
        return $this->entityManager->find($class, Uuid::fromString($id)) ?? throw new \LogicException(\sprintf('A movement names %s %s, which is not there.', $class, $id));
    }
}
