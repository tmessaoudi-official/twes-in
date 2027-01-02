<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Inventory\Domain\Exception\InvalidStockMovement;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Inventory\Domain\ValueObject\LotOnHand;
use App\Module\Inventory\Domain\ValueObject\RunningValue;
use App\Module\Inventory\Domain\ValueObject\StockLevel;
use App\Module\Inventory\Domain\ValueObject\StockLevelSearch;
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Module\Inventory\Domain\ValueObject\StockMovementSearch;
use App\Module\Inventory\Domain\ValueObject\StockValue;
use App\Module\Inventory\Domain\ValueObject\TypedCost;
use App\Module\Products\Domain\Model\Product;
use App\Shared\Application\Transactions;
use App\Shared\Domain\ValueObject\DateRange;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use BcMath\Number;
use Symfony\Component\Uid\Uuid;

final class InMemoryStockMovements implements StockMovementRepository
{
    /** @var list<StockMovement> */
    public array $movements = [];
    /**
     * "lock <product> <location>" and "onHand <product> <location>", with " in transaction" while one is open, and
     * "lockValue <product>" and "readAgain <movement>", in call order.
     *
     * @var list<string>
     */
    public array $calls = [];
    public ?Transactions $transactions = null;

    public function save(StockMovement ...$movements): void
    {
        foreach ($movements as $movement) {
            $product = $movement->getProduct();
            if ($product->standingFor() !== $product) {
                throw new InvalidStockMovement('productId', 'The product was merged into another.', reason: 'product_merged', params: ['reference' => $product->getReference(), 'kept' => $product->standingFor()->getReference()]);
            }
        }
        foreach ($movements as $movement) {
            if (!\in_array($movement, $this->movements, true)) {
                $this->holdKeys($movement);
                RunningValue::of($this->valuedTotalsOf($movement->getProduct()))->take($movement);
            }
            if (!\in_array($movement, $this->movements, true)) {
                $this->movements[] = $movement;
            }
        }
    }

    /** The table's two unique keys, whose nulls are equal: a movement the database would refuse is refused here. */
    private function holdKeys(StockMovement $movement): void
    {
        foreach ($this->movements as $each) {
            $sameSource = null !== $movement->getSourceId() && true === $each->getSourceId()?->equals($movement->getSourceId())
                && [$each->getSourceType(), $each->getProduct(), $each->getLocation(), $each->getKind(), $each->getLot(), $each->getSourcePart()] === [$movement->getSourceType(), $movement->getProduct(), $movement->getLocation(), $movement->getKind(), $movement->getLot(), $movement->getSourcePart()];
            if ($sameSource || (null !== $movement->getReverses() && $each->getReverses() === $movement->getReverses())) {
                throw new \RuntimeException(\sprintf('The database refuses it: %s holds a movement of %s from %s already.', $sameSource ? 'uniq_stock_movement_source' : 'uniq_stock_movement_reverses_movement', $movement->getProduct()->getReference(), $movement->getSourceType()));
            }
        }
    }

    public function averageCostOf(Product $product): ?string
    {
        $totals = $this->valuedTotalsOf($product);

        return RunningValue::of($totals)->average($product->getDetails()->costPrice);
    }

    public function ofReversing(Uuid $invoiceId, Uuid $companyId): array
    {
        return array_values(array_filter(
            $this->movements,
            static fn (StockMovement $movement): bool => (true === $movement->getReversesSourceId()?->equals($invoiceId)) && $movement->getCompany()->getId()->equals($companyId),
        ));
    }

    public function valuedTotalsBefore(StockMovement $movement): array
    {
        $this->lockValueOf($movement->getProduct()->getId());
        $quantity = new Number('0.000');
        $amount = new Number('0.0000000');
        foreach ($this->movements as $earlier) {
            if ($earlier === $movement) {
                break;
            }
            if ($earlier->getProduct() === $movement->getProduct() && null !== $earlier->getUnitCost()) {
                $quantity = $quantity->add($earlier->getQuantity());
                $amount = $amount->add(new Number($earlier->getQuantity())->mul($earlier->getUnitCost()))->add($earlier->getRevaluation() ?? '0');
            }
        }

        return ['quantity' => $quantity->value, 'amount' => $amount->value];
    }

    public function valuedAfter(StockMovement $movement): array
    {
        $index = array_search($movement, $this->movements, true);
        if (false === $index) {
            return [];
        }

        return array_values(array_filter(
            \array_slice($this->movements, $index + 1),
            static fn (StockMovement $later): bool => $later->getProduct() === $movement->getProduct() && null !== $later->getUnitCost(),
        ));
    }

    public function saveValued(StockMovement $movement): void
    {
        if (!\in_array($movement, $this->movements, true)) {
            $this->holdKeys($movement);
            $this->movements[] = $movement;
        }
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?StockMovement
    {
        return array_find($this->movements, static fn (StockMovement $each): bool => $each->getId()->equals($id) && $each->getCompany()->getId()->equals($companyId));
    }

    /**
     * Nothing to read: every run holds the same object, so what another changed is there already. When it was asked is
     * kept, since a movement read again before its stock is held may change before it is.
     */
    public function readAgain(StockMovement ...$movements): void
    {
        foreach ($movements as $movement) {
            $this->calls[] = 'readAgain '.$movement->getId()->toRfc4122();
        }
    }

    public function valuedTotalsOf(Product $product): array
    {
        $quantity = new Number('0.000');
        $amount = new Number('0.0000000');
        foreach ($this->movements as $earlier) {
            if ($earlier->getProduct() === $product && null !== $earlier->getUnitCost()) {
                $quantity = $quantity->add($earlier->getQuantity());
                $amount = $amount->add(new Number($earlier->getQuantity())->mul($earlier->getUnitCost()))->add($earlier->getRevaluation() ?? '0');
            }
        }

        return ['quantity' => $quantity->value, 'amount' => $amount->value];
    }

    public function lastTypedCostOf(Product $product): ?TypedCost
    {
        $latest = null;
        foreach ($this->movements as $movement) {
            if ($movement->getProduct() === $product && $movement->isCostTyped() && !$this->isTakenBack($movement) && (null === $latest || $movement->getAt() >= $latest->getAt())) {
                $latest = $movement;
            }
        }
        $cost = $latest?->getUnitCost();

        return null === $latest || null === $cost ? null : new TypedCost($cost, $latest->getAt());
    }

    public function keptInsteadOf(Product $product): ?string
    {
        return $product->standingFor() === $product ? null : $product->standingFor()->getReference();
    }

    public function isTakenBack(StockMovement $movement): bool
    {
        $of = fn (string $sourceType): array => array_filter($this->movements, static fn (StockMovement $m): bool => $m->getSourceType() === $sourceType && true === $m->getReversesSourceId()?->equals($movement->getId()));

        return array_any($this->movements, static fn (StockMovement $m): bool => $m->getReverses() === $movement)
            || \count($of(StockMovement::SOURCE_IMPORT_UNDO)) > \count($of(StockMovement::SOURCE_IMPORT_REDO));
    }

    public function ofSource(string $sourceType, Uuid $sourceId, Uuid $companyId): array
    {
        return array_values(array_filter(
            $this->movements,
            static fn (StockMovement $m) => $m->getSourceType() === $sourceType && true === $m->getSourceId()?->equals($sourceId) && $m->getCompany()->getId()->equals($companyId),
        ));
    }

    public function reversalsOf(array $movementIds, Uuid $companyId): array
    {
        $wanted = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $movementIds);
        $reversals = [];
        foreach ($this->movements as $m) {
            $reversed = $m->getReverses()?->getId()->toRfc4122();
            if (null !== $reversed && \in_array($reversed, $wanted, true) && $m->getCompany()->getId()->equals($companyId)) {
                $reversals[$reversed] = $m->getId()->toRfc4122();
            }
        }

        return $reversals;
    }

    public function ofImportRun(Uuid $runId, Uuid $companyId): array
    {
        return array_values(array_filter(
            $this->movements,
            static fn (StockMovement $m) => true === $m->getImportRunId()?->equals($runId) && $m->getCompany()->getId()->equals($companyId),
        ));
    }

    public function ofImportRunWhereAProductFell(Uuid $runId, Uuid $companyId): array
    {
        $moved = $this->ofImportRun($runId, $companyId);
        $taken = [];
        foreach ($moved as $movement) {
            if (-1 === new Number($movement->getQuantity())->compare(0)) {
                $taken[$movement->getProduct()->getId()->toRfc4122()] = true;
            }
        }

        return array_values(array_filter($moved, static fn (StockMovement $m): bool => isset($taken[$m->getProduct()->getId()->toRfc4122()])));
    }

    public function countsOfImportRun(Uuid $runId, Uuid $companyId): array
    {
        $counted = array_filter($this->ofImportRun($runId, $companyId), static fn (StockMovement $m): bool => StockMovement::SOURCE_COUNT === $m->getSourceType());

        return ['counted' => \count($counted), 'differences' => \count(array_filter($counted, static fn (StockMovement $m): bool => 0 !== new Number($m->getQuantity())->compare(0)))];
    }

    public function countedSince(Uuid $productId, Uuid $locationId, \DateTimeImmutable $since, ?Uuid $exceptRunId, Uuid $companyId): bool
    {
        foreach ($this->movements as $m) {
            if ($m->getCompany()->getId()->equals($companyId) && $m->getProduct()->getId()->equals($productId) && $m->getLocation()->getId()->equals($locationId) && StockMovement::SOURCE_COUNT === $m->getSourceType() && $m->getAt() >= $since && (null === $exceptRunId || !($m->getImportRunId()?->equals($exceptRunId) ?? false)) && !$this->isTakenBack($m)) {
                return true;
            }
        }

        return false;
    }

    public function movedSinceLastCount(Uuid $productId, Uuid $locationId, Uuid $companyId): bool
    {
        $here = array_filter($this->movements, static fn (StockMovement $m) => $m->getCompany()->getId()->equals($companyId) && $m->getProduct()->getId()->equals($productId) && $m->getLocation()->getId()->equals($locationId));
        $counted = null;
        foreach ($here as $m) {
            if (StockMovement::SOURCE_COUNT === $m->getSourceType() && !$this->isTakenBack($m) && (null === $counted || $m->getAt() > $counted)) {
                $counted = $m->getAt();
            }
        }
        foreach ($here as $m) {
            if (!\in_array($m->getSourceType(), [StockMovement::SOURCE_COUNT, StockMovement::SOURCE_COST_CORRECTION], true) && StockMovement::SOURCE_COUNT !== $m->getReverses()?->getSourceType() && 0 !== bccomp($m->getQuantity(), '0', 3) && (null === $counted || $m->getAt() >= $counted)) {
                return true;
            }
        }

        return false;
    }

    /** What another run does while this one waits for its first lock, once. */
    public ?\Closure $whileWaitingForALock = null;

    public function lockValueOf(Uuid $productId): void
    {
        $this->waitForTheLock();
        $this->calls[] = 'lockValue '.$productId->toRfc4122();
    }

    private function waitForTheLock(): void
    {
        $other = $this->whileWaitingForALock;
        $this->whileWaitingForALock = null;
        if (null !== $other) {
            $other();
        }
    }

    public function lockStockOf(Uuid $productId, Uuid $locationId): void
    {
        $this->waitForTheLock();
        $this->calls[] = $this->call('lock', $productId, $locationId);
    }

    public function onHand(Uuid $productId, Uuid $locationId, ?Uuid $lotId = null): string
    {
        $this->calls[] = $this->call('onHand', $productId, $locationId);
        $sum = new Number('0.000');
        foreach ($this->movements as $movement) {
            if ($movement->getProduct()->getId()->equals($productId) && $movement->getLocation()->getId()->equals($locationId) && (null === $lotId || true === $movement->getLot()?->getId()->equals($lotId))) {
                $sum = $sum->add($movement->getQuantity());
            }
        }

        return $sum->value;
    }

    public function sellableInEstablishment(Uuid $productId, Uuid $establishmentId, bool $quarantineCounted): string
    {
        $sum = new Number('0.000');
        foreach ($this->movements as $movement) {
            if ($movement->getProduct()->getId()->equals($productId) && $movement->getLocation()->getEstablishment()->getId()->equals($establishmentId)
                && ($quarantineCounted || StockLocationKind::Quarantine !== $movement->getLocation()->getKind())) {
                $sum = $sum->add($movement->getQuantity());
            }
        }

        return $sum->value;
    }

    public function onHandOfLot(Uuid $lotId): string
    {
        $sum = new Number('0.000');
        foreach ($this->movements as $movement) {
            if (true === $movement->getLot()?->getId()->equals($lotId)) {
                $sum = $sum->add($movement->getQuantity());
            }
        }

        return $sum->value;
    }

    public function lotsAt(Uuid $productId, Uuid $locationId): array
    {
        $sums = [];
        $lots = [];
        foreach ($this->movements as $movement) {
            $lot = $movement->getLot();
            if (null !== $lot && $movement->getProduct()->getId()->equals($productId) && $movement->getLocation()->getId()->equals($locationId)) {
                $key = $lot->getId()->toRfc4122();
                $lots[$key] = $lot;
                $sums[$key] = ($sums[$key] ?? new Number('0.000'))->add($movement->getQuantity());
            }
        }

        return \array_map(static fn (string $key): LotOnHand => new LotOnHand($lots[$key], $sums[$key]->value), array_keys($sums));
    }

    public function valuation(Uuid $companyId): array
    {
        $rows = [];
        foreach ($this->movements as $movement) {
            if (!$movement->getCompany()->getId()->equals($companyId)) {
                continue;
            }
            $key = $movement->getProduct()->getId()->toRfc4122();
            $cost = $movement->getUnitCost();
            $row = $rows[$key] ?? ['q' => new Number('0.000'), 'v' => new Number('0.0000000'), 'u' => new Number('0.000')];
            $row['q'] = $row['q']->add($movement->getQuantity());
            if (null === $cost) {
                $row['u'] = $row['u']->add($movement->getQuantity());
            } else {
                $row['v'] = $row['v']->add(new Number($movement->getQuantity())->mul($cost))->add($movement->getRevaluation() ?? '0');
            }
            $rows[$key] = $row;
        }

        $values = [];
        foreach ($rows as $key => $row) {
            if (0 !== $row['q']->compare(0) || 0 !== $row['v']->compare(0)) {
                $values[] = new StockValue(Uuid::fromString($key), $row['q']->value, $row['v']->value, $row['u']->value);
            }
        }

        return $values;
    }

    public function totalsOf(Uuid $companyId, array $productIds, bool $quarantineCounted, ?Uuid $establishmentId = null): array
    {
        $totals = [];
        foreach ($productIds as $id) {
            $totals[$id->toRfc4122()] = new Number('0.000');
        }
        foreach ($this->movements as $movement) {
            $key = $movement->getProduct()->getId()->toRfc4122();
            $there = (null === $establishmentId || $movement->getLocation()->getEstablishment()->getId()->equals($establishmentId))
                && ($quarantineCounted || StockLocationKind::Quarantine !== $movement->getLocation()->getKind());
            if ($movement->getCompany()->getId()->equals($companyId) && isset($totals[$key]) && $there) {
                $totals[$key] = $totals[$key]->add($movement->getQuantity());
            }
        }

        return \array_map(static fn (Number $total): string => $total->value, $totals);
    }

    public function productsHeld(Uuid $companyId): array
    {
        $held = [];
        foreach ($this->levels($companyId) as $level) {
            $location = $level->locationId->toRfc4122();
            $product = $level->productId->toRfc4122();
            $quantity = is_numeric($level->quantity) ? $level->quantity : throw new \LogicException('A stock level is a number.');
            $held[$location][$product] = ($held[$location][$product] ?? new Number('0'))->add($quantity);
        }

        $products = [];
        foreach ($held as $location => $quantities) {
            foreach ($quantities as $product => $quantity) {
                if (1 === $quantity->compare(0)) {
                    $products[$location][] = $product;
                }
            }
        }

        return $products;
    }

    /** @return list<StockLevel> what a test finds on every shelf: each product, location and lot something moved in */
    public function levels(Uuid $companyId): array
    {
        $sums = [];
        $lots = [];
        foreach ($this->movements as $movement) {
            if (!$movement->getCompany()->getId()->equals($companyId)) {
                continue;
            }
            $key = $movement->getProduct()->getId()->toRfc4122().'|'.$movement->getLocation()->getId()->toRfc4122().'|'.$movement->getLot()?->getId()->toRfc4122();
            $lots[$key] = $movement->getLot();
            $sums[$key] = ($sums[$key] ?? new Number('0.000'))->add($movement->getQuantity());
        }

        return \array_map(static function (string $key, Number $quantity) use ($lots): StockLevel {
            [$product, $location] = explode('|', $key);
            $lot = $lots[$key];

            return new StockLevel(Uuid::fromString($product), Uuid::fromString($location), $quantity->value, $lot?->getId(), $lot?->getCode(), $lot?->getExpiresOn()?->format('Y-m-d'), null !== $lot?->getReleasedAt());
        }, array_keys($sums), $sums);
    }

    public function levelsOf(Uuid $companyId, Uuid $productId): array
    {
        return array_values(array_filter($this->levels($companyId), static fn (StockLevel $level): bool => $level->productId->equals($productId)));
    }

    public function awaitsCost(Uuid $companyId, Uuid $productId): bool
    {
        return array_any($this->movements, static fn (StockMovement $movement): bool => $movement->getProduct()->getId()->equals($productId) && $movement->isCostToComplete());
    }

    /**
     * The page the database would answer is the database's own job — grouping, searching and ordering are SQL here,
     * and a unit test that wants them tests the real repository. This one pages what it has totalled, so a caller
     * reading a page still reads rows, and says plainly that it ignores the rest.
     */
    public function searchLevels(Uuid $companyId, StockLevelSearch $search, PageRequest $page): Page
    {
        $levels = $this->levels($companyId);

        return new Page(\array_slice($levels, $page->offset(), $page->size), \count($levels), $page);
    }

    public function searchMovements(Uuid $companyId, StockMovementSearch $search, PageRequest $page): Page
    {
        $words = mb_strtolower(trim($search->text ?? ''));
        $matching = array_values(array_filter(
            $this->movements,
            fn (StockMovement $m) => $m->getCompany()->getId()->equals($companyId)
                && ([] === $search->products || \in_array($m->getProduct()->getId()->toRfc4122(), \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $search->products), true))
                && ([] === $search->locations || \in_array($m->getLocation()->getId()->toRfc4122(), \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $search->locations), true))
                && ([] === $search->kinds || \in_array($m->getKind(), $search->kinds, true))
                && ([] === $search->sourceTypes || \in_array($m->getSourceType(), $search->sourceTypes, true))
                && ([] === $search->reasons || \in_array($m->getReason(), $search->reasons, true))
                && (null === $search->costToComplete || $m->isCostToComplete() === $search->costToComplete)
                && (null === $search->movedOn || self::movedOn($m->getAt(), $search->movedOn, $search->timezone))
                && (null === $search->withoutStock || $this->soldWithoutStock($m) === $search->withoutStock)
                && ('' === trim($search->lot ?? '') || mb_strtolower((string) $m->getLot()?->getCode()) === mb_strtolower(trim((string) $search->lot)))
                && ('' === $words || str_contains(mb_strtolower(
                    $m->getProduct()->getReference().' '.$m->getProduct()->getDetails()->name.' '.$m->getLocation()->getCode().' '.$m->getLocation()->getName(),
                ), $words)),
        ));
        // Newest first, as the database orders it, so a test reads the same order either side of the port.
        usort($matching, static fn (StockMovement $a, StockMovement $b) => $b->getAt() <=> $a->getAt());

        return new Page(\array_slice($matching, $page->offset(), $page->size), \count($matching), $page);
    }

    public function soldWithoutStockAmong(Uuid $companyId, array $movements): array
    {
        return array_values(\array_map(
            static fn (StockMovement $m): string => $m->getId()->toRfc4122(),
            array_filter($movements, fn (StockMovement $m): bool => $m->getCompany()->getId()->equals($companyId) && $this->soldWithoutStock($m)),
        ));
    }

    /** What the database's WITHOUT_STOCK answers: a sale its place could not cover, and no count there since. */
    private function soldWithoutStock(StockMovement $sold): bool
    {
        if (!\in_array($sold->getSourceType(), [StockMovement::SOURCE_DELIVERY_NOTE, StockMovement::SOURCE_INVOICE], true) || -1 !== new Number($sold->getQuantity())->compare(0)) {
            return false;
        }
        $samePlace = static fn (StockMovement $m): bool => $m->getCompany()->getId()->equals($sold->getCompany()->getId()) && $m->getLocation()->getId()->equals($sold->getLocation()->getId());
        $upTo = new Number('0');
        foreach ($this->movements as $m) {
            $before = $m->getAt() < $sold->getAt() || ($m->getAt() == $sold->getAt() && strcmp($m->getId()->toRfc4122(), $sold->getId()->toRfc4122()) <= 0);
            if ($samePlace($m) && $m->getProduct()->getId()->equals($sold->getProduct()->getId()) && $before) {
                $upTo = $upTo->add($m->getQuantity());
            }
        }
        if (-1 !== $upTo->compare(0)) {
            return false;
        }
        $kept = $sold->getProduct()->getMergedInto()?->getId();

        return !array_any($this->movements, static fn (StockMovement $m): bool => $samePlace($m) && StockMovement::SOURCE_COUNT === $m->getSourceType()
            && ($m->getProduct()->getId()->equals($sold->getProduct()->getId()) || (null !== $kept && $m->getProduct()->getId()->equals($kept)))
            && ($m->getAt() > $sold->getAt() || ($m->getAt() == $sold->getAt() && strcmp($m->getId()->toRfc4122(), $sold->getId()->toRfc4122()) > 0)));
    }

    public function countAt(Uuid $locationId): int
    {
        return \count(array_filter($this->movements, static fn (StockMovement $m) => $m->getLocation()->getId()->equals($locationId)));
    }

    public function countsByLocation(Uuid $companyId): array
    {
        $counts = [];
        foreach ($this->movements as $one) {
            $id = $one->getLocation()->getId()->toRfc4122();
            if ($one->getCompany()->getId()->equals($companyId)) {
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }

        return $counts;
    }

    public function countOf(Uuid $productId, Uuid $locationId): int
    {
        return \count(array_filter(
            $this->movements,
            static fn (StockMovement $m) => $m->getProduct()->getId()->equals($productId) && $m->getLocation()->getId()->equals($locationId),
        ));
    }

    private function call(string $name, Uuid $productId, Uuid $locationId): string
    {
        return \sprintf('%s %s %s%s', $name, $productId->toRfc4122(), $locationId->toRfc4122(), true === $this->transactions?->active() ? ' in transaction' : '');
    }

    /** The day a movement happened on in the company's calendar, inside the interval: what the database's moments answer. */
    private static function movedOn(\DateTimeImmutable $at, DateRange $range, string $timezone): bool
    {
        $day = $at->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d');

        return (null === $range->from || $day >= $range->from) && (null === $range->to || $day <= $range->to);
    }
}
