<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Import;

use App\ImportExport\Application\Undo\ImportedStock;
use App\ImportExport\Application\Undo\ImportNotRestored;
use App\Module\Inventory\Application\ReceiptCost\CostsGivenBack;
use App\Module\Inventory\Application\ReceiptCost\ReceiptCosts;
use App\Module\Inventory\Application\Watch\RaiseStockAlerts;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use App\Tenancy\Domain\Model\Company;
use BcMath\Number;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The stock an import wrote, taken back by a movement of its own the other way, worth what it came in at, and given
 * again the same way when the bin restores the undo. A count taken there since, or goods gone out so that taking it
 * back would leave less than nothing, stand on it, and a product merged away since holds none of it any more: it stays,
 * and the answer says why; nor is it given again to a product counted otherwise since. A product's cost the goods moved as they came in stays too, and is said. Runs inside the undo's or the
 * restore's transaction, holding each product's stock at each place, in one order, as every writer of stock does.
 */
final readonly class UndoImportedStock implements ImportedStock
{
    public function __construct(
        private StockMovementRepository $movements,
        private ClockInterface $clock,
        private LiveChanges $liveChanges,
        private RaiseStockAlerts $alerts,
        private ReceiptCosts $receiptCosts,
        private CostsGivenBack $costsGivenBack,
    ) {
    }

    public function hold(Company $company, Uuid $runId): void
    {
        $this->held($this->movements->ofImportRun($runId, $company->getId()));
    }

    public function takeBack(Company $company, Uuid $runId, Uuid $undoId, ?Uuid $actorUserId): array
    {
        $takenBack = $kept = $reversals = $costs = [];
        foreach ($this->held($this->movements->ofImportRun($runId, $company->getId())) as $movement) {
            if (0 === new Number($movement->getQuantity())->compare(0)) {
                continue;
            }
            $reason = $this->standingOn($movement, $movement->getAt(), $runId, $movement->getQuantity());
            if (null !== $reason) {
                $kept[] = ['reference' => $movement->getProduct()->getReference(), 'location' => $movement->getLocation()->getCode(), 'reason' => $reason];
                continue;
            }
            $reversals[] = [$movement, StockMovement::reversal($movement, StockMovement::SOURCE_IMPORT_UNDO, self::sourceOf($undoId, $movement), $actorUserId, $this->clock->now())];
            if (null !== $this->receiptCosts->movedBy($company, $movement->getProduct(), $movement->getId())) {
                $costs[$movement->getProduct()->getReference()] = true;
            }
            $takenBack[] = ['reference' => $movement->getProduct()->getReference(), 'location' => $movement->getLocation()->getCode(), 'quantity' => new Number($movement->getQuantity())->round($movement->getProduct()->getUnit()->getDecimals())->value];
        }
        $this->savedWithTheirCosts($reversals);
        $this->told($company, array_column($reversals, 1), $actorUserId, 'stock.import_undone');

        return ['takenBack' => $takenBack, 'kept' => $kept, 'costsKept' => \array_map(\strval(...), array_keys($costs))];
    }

    public function putBack(Company $company, Uuid $runId, Uuid $undoId, ?Uuid $actorUserId): void
    {
        $taken = [];
        foreach ($this->movements->ofImportRun($runId, $company->getId()) as $movement) {
            array_push($taken, ...$this->movements->ofSource(StockMovement::SOURCE_IMPORT_UNDO, self::sourceOf($undoId, $movement), $company->getId()));
        }
        $again = $costs = $stands = [];
        foreach ($this->held($taken) as $reversal) {
            // Nothing of it standing, the product was free to change: its pieces are not put back as metres.
            $reason = $reversal->stillFitsItsProduct() ? $this->standingOn($reversal, $reversal->getAt(), $runId, $reversal->getQuantity()) : 'product_changed';
            if (null !== $reason) {
                $stands[] = ['reference' => $reversal->getProduct()->getReference(), 'location' => $reversal->getLocation()->getCode(), 'reason' => $reason];
                continue;
            }
            $restored = StockMovement::reversal($reversal, StockMovement::SOURCE_IMPORT_REDO, $reversal->getSourceId() ?? throw new \LogicException('An undo\'s movement names its source.'), $actorUserId, $this->clock->now());
            $again[] = $restored;
            // What the undo gave back of the cost of the goods gone meanwhile leaves again with it.
            foreach ($this->movements->ofSource(StockMovement::SOURCE_COST_CORRECTION, $reversal->getId(), $company->getId()) as $given) {
                $costs[] = StockMovement::costGivenBack($restored, new Number($given->getRevaluation() ?? '0')->mul(-1)->value);
            }
        }
        if ([] !== $stands) {
            throw new ImportNotRestored($stands);
        }
        if ([] !== $again) {
            $this->movements->save(...$again);
        }
        foreach ($costs as $cost) {
            $this->movements->saveValued($cost);
        }
        $this->told($company, $again, $actorUserId, 'stock.import_restored');
    }

    /**
     * What stands on a movement taken back: its product merged away since, whose stock went to the product kept; a count
     * since, which replaced what was there; or goods gone out since, so that taking it back leaves less than nothing.
     *
     * @param numeric-string $quantity what the movement moved, signed
     */
    private function standingOn(StockMovement $movement, \DateTimeImmutable $at, Uuid $runId, string $quantity): ?string
    {
        if ($movement->getProduct()->isMergedAway()) {
            return 'product_merged';
        }
        if ($this->movements->countedSince($movement->getProduct()->getId(), $movement->getLocation()->getId(), $at, $runId, $movement->getCompany()->getId())) {
            return 'counted_since';
        }
        $left = new Number($this->movements->onHand($movement->getProduct()->getId(), $movement->getLocation()->getId(), $movement->getLot()?->getId()))->sub($quantity);

        return -1 === $left->compare(0) ? 'below_zero' : null;
    }

    /**
     * The movements, each product's stock at each place held until the transaction ends, taken in one order.
     *
     * @param list<StockMovement> $movements
     *
     * @return list<StockMovement>
     */
    private function held(array $movements): array
    {
        usort($movements, static fn (StockMovement $a, StockMovement $b): int => [$a->getProduct()->getId()->toRfc4122(), $a->getLocation()->getId()->toRfc4122(), $a->getId()->toRfc4122()] <=> [$b->getProduct()->getId()->toRfc4122(), $b->getLocation()->getId()->toRfc4122(), $b->getId()->toRfc4122()]);
        $locked = [];
        foreach ($movements as $movement) {
            $key = $movement->getProduct()->getId()->toRfc4122().' '.$movement->getLocation()->getId()->toRfc4122();
            if (!isset($locked[$key])) {
                $this->movements->lockStockOf($movement->getProduct()->getId(), $movement->getLocation()->getId());
                $locked[$key] = true;
            }
        }

        return $movements;
    }

    /**
     * The counter-movements, each with what the goods gone meanwhile had taken of the cost it takes back. A product none
     * of whose goods left is saved with the others, in one write; one whose goods did is written movement by movement,
     * the latest first, since each share is read as if those after it had never come.
     *
     * @param list<array{StockMovement, StockMovement}> $reversals each movement of the file and what takes it back
     */
    private function savedWithTheirCosts(array $reversals): void
    {
        $products = [];
        foreach ($reversals as $pair) {
            $products[$pair[0]->getProduct()->getId()->toRfc4122()][] = $pair;
        }
        // Every product's worth held before any is read, in the order every writer takes them.
        ksort($products);
        foreach ($products as $pairs) {
            $this->movements->lockValueOf($pairs[0][0]->getProduct()->getId());
        }
        $whole = [];
        foreach ($products as $productId => $pairs) {
            usort($pairs, static fn (array $a, array $b): int => [$b[0]->getAt(), $b[0]->getId()->toRfc4122()] <=> [$a[0]->getAt(), $a[0]->getId()->toRfc4122()]);
            if (!$this->costsGivenBack->goodsGoneAfter($pairs[array_key_last($pairs)][0])) {
                array_push($whole, ...array_column($pairs, 1));
                unset($products[$productId]);
                continue;
            }
            $products[$productId] = $pairs;
        }
        if ([] !== $whole) {
            $this->movements->save(...$whole);
        }
        foreach ($products as $pairs) {
            foreach ($pairs as [$movement, $reversal]) {
                $share = $this->costsGivenBack->share($movement);
                $this->movements->save($reversal);
                if (null !== $share) {
                    $this->movements->saveValued(StockMovement::costGivenBack($reversal, $share));
                }
            }
        }
    }

    /** @param list<StockMovement> $movements what was saved */
    private function told(Company $company, array $movements, ?Uuid $actorUserId, string $action): void
    {
        if ([] === $movements) {
            return;
        }
        $products = [];
        foreach ($movements as $movement) {
            $products[$movement->getProduct()->getId()->toRfc4122()] = $movement->getProduct()->getId();
        }
        foreach ($products as $productId) {
            $this->liveChanges->stage(new LiveChange('stock', $productId, $action, $actorUserId, $company->getId()));
        }
        $this->alerts->raiseFalls($movements);
    }

    /** One movement of the undo per movement of the import, so two of one product at one place stay two. */
    private static function sourceOf(Uuid $undoId, StockMovement $movement): Uuid
    {
        return Uuid::v5($undoId, $movement->getId()->toRfc4122());
    }
}
