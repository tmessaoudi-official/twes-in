<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\Merge;

use App\Module\Inventory\Application\Watch\RaiseStockAlerts;
use App\Module\Inventory\Domain\Model\StockLot;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockLocationRepository;
use App\Module\Inventory\Domain\Repository\StockLotRepository;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Shared\Application\Effect;
use App\Shared\Application\Effects;
use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use BcMath\Number;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The stock of products merged into another (docs/SPEC.md § 7, the merge rulings): what each held, place by place and
 * lot by lot, goes to the product kept as a pair of movements, worth there what it was worth, and comes back the same
 * way when the merge is undone. Every lot of a product merged away has its twin under the product kept from then on,
 * by code and date, so goods coming back later for it find their lot. Runs inside the merge's transaction, whose lock
 * on the products' rows it shares; the products' stock it locks itself, as every writer of stock does.
 */
final readonly class CarryMergedStock
{
    /** What the merge carried to the product kept, its units and their worth, said to whoever merged. */
    public const string MERGE_CARRIED = 'stock.merge_carried';

    public function __construct(
        private StockMovementRepository $movements,
        private StockLotRepository $lots,
        private StockLocationRepository $locations,
        private ProductRepository $products,
        private ClockInterface $clock,
        private LiveChanges $liveChanges,
        private ?RaiseStockAlerts $alerts = null,
        private ?Effects $effects = null,
    ) {
    }

    /**
     * Why carrying this stock would be refused, read before the merge asks its proof: the same tests `carry` makes, read
     * only and without a lock, so the merge's own run decides. A product the company does not hold is left to the merge.
     *
     * @param non-empty-list<Uuid> $mergedIds
     * @param bool                 $readsCosts whether the person merging reads costs
     *
     * @throws StockNotCarried
     */
    public function refusal(Uuid $companyId, Uuid $keptId, array $mergedIds, bool $readsCosts): void
    {
        $kept = $this->products->ofIdInCompany($keptId, $companyId);
        if (null === $kept) {
            return;
        }
        $this->refuseAwaitingCost($companyId, $kept);
        foreach (self::sorted($mergedIds) as $mergedId) {
            $merged = $this->products->ofIdInCompany($mergedId, $companyId);
            if (null === $merged) {
                continue;
            }
            // In `carry`'s order: every lot's twin first, then the receipts, then what each place holds.
            $twins = [];
            foreach ($this->lots->ofProduct($merged->getId()) as $lot) {
                $twins[$lot->getId()->toRfc4122()] = $this->datedTwin($kept, $lot);
            }
            $this->refuseAwaitingCost($companyId, $merged);
            foreach ($this->movements->levelsOf($companyId, $merged->getId()) as $level) {
                $quantity = is_numeric($level->quantity) ? $level->quantity : throw new \LogicException('A level\'s quantity is a number.');
                if (0 === new Number($quantity)->compare(0)) {
                    continue;
                }
                $this->refuseUnseen($readsCosts, $kept, $merged);
                $lot = null === $level->lotId ? null : $this->lots->ofIdInCompany($level->lotId, $companyId);
                if (null === $lot) {
                    continue;
                }
                $key = $lot->getId()->toRfc4122();
                // A lot opened while nothing was locked has its twin found now, as `carry` finds it.
                $twin = \array_key_exists($key, $twins) ? $twins[$key] : ($twins[$key] = $this->datedTwin($kept, $lot));
                $this->refuseSerialHeld($kept, $lot->getCode(), null === $twin ? '0' : $this->movements->onHandOfLot($twin->getId()), $quantity);
            }
        }
    }

    /**
     * What every writer of stock holds before the products' own rows, held as they hold it, so the merge takes it before
     * those rows too: the lots, then the stocks. Three meetings are left, which PostgreSQL ends: a receipt of the very lot
     * opened while this waited, which `carry` holds after the stocks; a draft written with the product after the documents
     * were held, then issued while this waited; and a file, which takes its products in the order of its rows. The person
     * reads the first two as busy; the worker runs the file again.
     *
     * @param non-empty-list<Uuid> $mergedIds
     */
    public function hold(Uuid $companyId, Uuid $keptId, array $mergedIds): void
    {
        // The lots of both sides, in the one order of every writer of lots: by product, then by code.
        $codes = [];
        foreach ($mergedIds as $mergedId) {
            foreach ($this->lots->codesOf($mergedId, $companyId) as $code) {
                foreach ([$keptId, $mergedId] as $productId) {
                    $codes[$productId->toRfc4122().' '.$code] = [$productId, $code];
                }
            }
        }
        ksort($codes);
        foreach ($codes as [$productId, $code]) {
            $this->lots->lock($productId, $code);
        }
        $this->holdStocks($keptId, $mergedIds);
    }

    /**
     * @param non-empty-list<Uuid> $mergedIds
     * @param bool                 $readsCosts whether the person merging reads costs: goods carried move what the product kept is worth
     *
     * @throws StockNotCarried
     */
    public function carry(Uuid $companyId, Uuid $mergeId, Uuid $keptId, array $mergedIds, bool $readsCosts, Uuid $actorUserId): void
    {
        $kept = $this->product($keptId, $companyId);
        $this->refuseAwaitingCost($companyId, $kept);
        $this->hold($companyId, $keptId, $mergedIds);
        $arrived = [];
        foreach (self::sorted($mergedIds) as $mergedId) {
            $merged = $this->product($mergedId, $companyId);
            $twins = [];
            foreach ($this->lots->ofProduct($merged->getId()) as $lot) {
                $twins[$lot->getId()->toRfc4122()] = $this->twin($kept, $lot);
            }
            $this->refuseAwaitingCost($companyId, $merged);
            $carried = [];
            foreach ($this->movements->levelsOf($companyId, $merged->getId()) as $level) {
                $quantity = is_numeric($level->quantity) ? $level->quantity : throw new \LogicException('A level\'s quantity is a number.');
                if (0 === new Number($quantity)->compare(0)) {
                    continue;
                }
                $this->refuseUnseen($readsCosts, $kept, $merged);
                $location = $this->locations->ofIdInCompany($level->locationId, $companyId)
                    ?? throw new \LogicException('A level is of one of the company\'s locations.');
                $lot = null === $level->lotId ? null : ($this->lots->ofIdInCompany($level->lotId, $companyId) ?? throw new \LogicException('A level is of one of the company\'s lots.'));
                // A lot opened for it while the merge waited for its stock has its twin found now.
                $twin = null === $lot ? null : ($twins[$lot->getId()->toRfc4122()] ??= $this->twin($kept, $lot));
                if (null !== $twin) {
                    $this->refuseSerialHeld($kept, $twin->getCode(), $this->movements->onHandOfLot($twin->getId()), $quantity);
                }
                $pair = StockMovement::carried($merged, $lot, $kept, $twin, $location, $quantity, self::sourceOf($mergeId, $merged), $actorUserId, $this->clock->now());
                array_push($carried, ...$pair);
                $arrived[] = $pair[1];
            }
            if ([] !== $carried) {
                $this->movements->save(...$carried);
                $this->liveChanges->stage(new LiveChange('stock', $merged->getId(), 'stock.merged', $actorUserId, $companyId));
            }
        }
        if ([] !== $arrived) {
            $this->liveChanges->stage(new LiveChange('stock', $kept->getId(), 'stock.merged', $actorUserId, $companyId));
            $this->alerts?->raiseFalls($arrived);
            // Goods are carried only for whoever reads costs (`costs_unseen` above), so their worth is theirs to hear.
            $quantity = new Number('0.000');
            $value = new Number('0.0000000');
            foreach ($arrived as $movement) {
                $quantity = $quantity->add($movement->getQuantity());
                $value = $value->add($movement->value());
            }
            $this->effects?->said(new Effect(self::MERGE_CARRIED, $kept->getId(), ['quantity' => $quantity->round(3)->value, 'value' => $value->round(4)->value]));
        }
    }

    /**
     * What the merge carried, carried back, worth what it arrived at: the product kept has moved nothing since, or the
     * undo was refused before this, so it gives back exactly what it took. The lots the merge opened stay, empty.
     *
     * @param non-empty-list<Uuid> $mergedIds
     */
    public function carryBack(Uuid $companyId, Uuid $mergeId, Uuid $keptId, array $mergedIds, ?Uuid $actorUserId): void
    {
        $kept = $this->product($keptId, $companyId);
        $this->holdStocks($keptId, $mergedIds);
        $returned = false;
        foreach (self::sorted($mergedIds) as $mergedId) {
            $merged = $this->product($mergedId, $companyId);
            $source = self::sourceOf($mergeId, $merged);
            $rows = $this->movements->ofSource(StockMovement::SOURCE_MERGE, $source, $companyId);
            $left = [];
            $arrived = [];
            foreach ($rows as $row) {
                $key = $row->getLocation()->getId()->toRfc4122().' '.($row->getLot()?->getCode() ?? '');
                if ($row->getProduct() === $merged) {
                    $left[$key] = $row;
                } elseif ($row->getProduct() === $kept) {
                    $arrived[$key] = $row;
                }
            }
            ksort($left);
            ksort($arrived);
            if (2 * \count($left) !== \count($rows) || array_keys($left) !== array_keys($arrived)) {
                throw new \LogicException(\sprintf('The goods merged from %s are not in pairs: they are not carried back.', $merged->getReference()));
            }
            $back = [];
            foreach ($arrived as $key => $row) {
                array_push($back, ...StockMovement::carried($kept, $row->getLot(), $merged, $left[$key]->getLot(), $row->getLocation(), $row->getQuantity(), $source, $actorUserId, $this->clock->now(), $row->getUnitCost()));
            }
            if ([] !== $back) {
                $this->movements->save(...$back);
                $this->liveChanges->stage(new LiveChange('stock', $merged->getId(), 'stock.merge_undone', $actorUserId, $companyId));
                $returned = true;
            }
        }
        if ($returned) {
            $this->liveChanges->stage(new LiveChange('stock', $kept->getId(), 'stock.merge_undone', $actorUserId, $companyId));
        }
    }

    /**
     * Nothing of the product kept nor of those merged into it moves until the merge ends: every movement's save takes this
     * lock first. All of them at once and in the one order of every writer of stock, after the lots as they all take them:
     * one pair after another, a delivery naming two of them could hold what the merge needed and need what it held.
     *
     * @param non-empty-list<Uuid> $mergedIds
     */
    private function holdStocks(Uuid $keptId, array $mergedIds): void
    {
        foreach (self::sorted([$keptId, ...$mergedIds]) as $locked) {
            $this->movements->lockValueOf($locked);
        }
    }

    /**
     * The lot of the product kept under the code of one merged into it: found, dated when it had no date, or opened, and
     * released where the lot merged was.
     *
     * @throws StockNotCarried when it holds another date: one lot has one date
     */
    private function twin(Product $kept, StockLot $lot): StockLot
    {
        $this->lots->lock($kept->getId(), $lot->getCode());
        // Both were read before their locks, to know what to lock: a date corrected meanwhile is read now.
        $lot = $this->lots->heldOfIdInCompany($lot->getId(), $kept->getCompany()->getId()) ?? throw new \LogicException('A lot is never deleted while its product is merged.');
        $twin = $this->lots->ofCode($kept->getId(), $lot->getCode());
        $twin = null === $twin ? null : $this->lots->heldOfIdInCompany($twin->getId(), $kept->getCompany()->getId());
        if (null === $twin) {
            $twin = StockLot::open($kept, $lot->getCode(), $lot->getExpiresOn(), $this->clock->now());
            $twin->releasedAs($lot);
            $this->lots->save($twin);

            return $twin;
        }
        self::refuseDatedOtherwise($kept, $lot, $twin);
        $dated = $twin->dated($lot->getExpiresOn());
        if ($twin->releasedAs($lot) || $dated) {
            $this->lots->save($twin);
        }

        return $twin;
    }

    /**
     * A cost entered later shares its difference over what left the product since the receipt; goods carried in and back
     * by an undo would read as goods gone, and a product merged away no longer moves: either waiting holds the merge.
     *
     * @throws StockNotCarried
     */
    private function refuseAwaitingCost(Uuid $companyId, Product $product): void
    {
        if ($this->movements->awaitsCost($companyId, $product->getId())) {
            throw new StockNotCarried('cost_pending', \sprintf('A receipt of %s waits for its cost: enter it before merging.', $product->getReference()), ['reference' => $product->getReference()]);
        }
    }

    /**
     * The lot of the product kept under this lot's code, read without a lock and refused when dated otherwise; null
     * where the merge would open it.
     *
     * @throws StockNotCarried
     */
    private function datedTwin(Product $kept, StockLot $lot): ?StockLot
    {
        $twin = $this->lots->ofCode($kept->getId(), $lot->getCode());
        if (null !== $twin) {
            self::refuseDatedOtherwise($kept, $lot, $twin);
        }

        return $twin;
    }

    /** @throws StockNotCarried */
    private function refuseUnseen(bool $readsCosts, Product $kept, Product $merged): void
    {
        if (!$readsCosts) {
            throw new StockNotCarried('costs_unseen', \sprintf('%s holds goods, which go to %s at what they are worth: only whoever reads costs merges them.', $merged->getReference(), $kept->getReference()));
        }
    }

    /**
     * A serial number is one unit: the product kept holding it already, or more of it arriving, refuses the merge.
     *
     * @param numeric-string $onHand   what the product kept holds of that number
     * @param numeric-string $quantity what arrives of it
     *
     * @throws StockNotCarried
     */
    private function refuseSerialHeld(Product $kept, string $code, string $onHand, string $quantity): void
    {
        if (ProductTracking::Serial === $kept->getTracking() && 1 === new Number($onHand)->add($quantity)->compare(1)) {
            throw new StockNotCarried('serial_held', \sprintf('%s already holds the serial number %s.', $kept->getReference(), $code), ['code' => $code]);
        }
    }

    /**
     * One lot has one date: a twin dated otherwise refuses the merge.
     *
     * @throws StockNotCarried
     */
    private static function refuseDatedOtherwise(Product $kept, StockLot $lot, StockLot $twin): void
    {
        $date = $lot->getExpiresOn()?->format('Y-m-d');
        $twinDate = $twin->getExpiresOn()?->format('Y-m-d');
        if (null !== $date && null !== $twinDate && $date !== $twinDate) {
            throw new StockNotCarried('lot_dated_otherwise', \sprintf('The lot %s is used by %s on %s and by %s on %s: one lot has one date.', $lot->getCode(), $kept->getReference(), $twinDate, $lot->getProduct()->getReference(), $date), ['code' => $lot->getCode()]);
        }
    }

    private function product(Uuid $id, Uuid $companyId): Product
    {
        return $this->products->ofIdInCompany($id, $companyId)
            ?? throw new \LogicException('The merge locked the products it merges, so each is there.');
    }

    /** One source per product merged away, so two carried to one place of the product kept are two rows. */
    private static function sourceOf(Uuid $mergeId, Product $merged): Uuid
    {
        return Uuid::v5($mergeId, $merged->getId()->toRfc4122());
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<Uuid> in one order, so two merges lock alike
     */
    private static function sorted(array $ids): array
    {
        usort($ids, static fn (Uuid $a, Uuid $b): int => strcmp($a->toRfc4122(), $b->toRfc4122()));

        return $ids;
    }
}
