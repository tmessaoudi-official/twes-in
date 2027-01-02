<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\Reversal;

use App\Module\Inventory\Application\ReceiptCost\CostsGivenBack;
use App\Module\Inventory\Application\ReceiptCost\ReceiptCosts;
use App\Module\Inventory\Application\StockMovementNotFound;
use App\Module\Inventory\Application\Watch\RaiseStockAlerts;
use App\Module\Inventory\Domain\Exception\InvalidStockMovement;
use App\Module\Inventory\Domain\Exception\StockMovementNotTakenBack;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockLotRepository;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Shared\Application\Effect;
use App\Shared\Application\Effects;
use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use BcMath\Number;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * « Annuler ce mouvement » (docs/SPEC.md § 7, the counter-movement ruling): a receipt, a loss or a move typed by
 * mistake is taken back by a new movement linked to it, which carries who took it back and leaves the original as it
 * was recorded. A move is taken back whole, both its legs. What stands on it refuses: a count since, which replaced
 * what was there, or goods gone since, so that taking it back would leave less than nothing. A count is never taken
 * back: the goods are counted again. The product's catalogue cost is not moved back; whoever takes back a receipt that
 * moved it is told the cost it stands at.
 */
final readonly class TakeBackStockMovement
{
    /** A receipt taken back had moved the product's cost, which stays where it is: said to whoever took it back. */
    public const string REVERSED_COST_KEPT = 'stock.reversed_cost_kept';
    /** Goods sold meanwhile had left at an average the receipt had moved: what that changed of the cost of sales, signed. */
    public const string REVERSED_COST_OF_SALES = 'stock.reversed_cost_of_sales';

    public function __construct(
        private StockMovementRepository $movements,
        private StockLotRepository $lots,
        private Transactions $transactions,
        private ClockInterface $clock,
        private LiveChanges $liveChanges,
        private ?RaiseStockAlerts $alerts = null,
        private ?ReceiptCosts $receiptCosts = null,
        private ?Effects $effects = null,
        private ?CostsGivenBack $costsGivenBack = null,
    ) {
    }

    /**
     * @param bool $costShown whether whoever takes it back reads costs, so the cost a receipt left is said with its figure
     *
     * @return StockMovement the counter-movement of the movement asked for
     *
     * @throws StockMovementNotFound
     * @throws StockMovementNotTakenBack
     * @throws InvalidStockMovement
     */
    public function takeBack(Company $company, Uuid $movementId, ?Uuid $actorUserId, bool $costShown): StockMovement
    {
        return $this->transactions->run(function () use ($company, $movementId, $actorUserId, $costShown): StockMovement {
            $asked = $this->movements->ofIdInCompany($movementId, $company->getId()) ?? throw new StockMovementNotFound();
            $refused = $asked->whyNotTakenBack();
            if (null !== $refused) {
                throw new StockMovementNotTakenBack($refused, \sprintf('A movement from %s is not taken back here.', $asked->getSourceType()));
            }
            $legs = $this->legsOf($company, $asked);
            $this->holdAsTheyStand($company, $legs);
            $now = $this->clock->now();
            $reversals = [];
            $answer = null;
            $share = null;
            foreach ($legs as $leg) {
                $this->standsOn($leg);
                $share = StockMovement::SOURCE_RECEIPT === $leg->getSourceType() ? $this->costsGivenBack?->share($leg) : null;
                $reversal = StockMovement::takenBack($leg, $actorUserId, $now);
                $this->inStockOnce($reversal);
                $reversals[] = $reversal;
                if ($leg->getId()->equals($asked->getId())) {
                    $answer = $reversal;
                }
            }
            $this->movements->save(...$reversals);
            if (null !== $share) {
                $this->movements->saveValued(StockMovement::costGivenBack($reversals[0], $share));
            }
            $this->alerts?->raise($reversals);
            $this->said($company, $asked->getProduct(), $share, StockMovement::SOURCE_RECEIPT === $asked->getSourceType() ? [$asked] : [], $costShown, $actorUserId);

            return $answer ?? throw new \LogicException('The movement asked for is one of its own legs.');
        });
    }

    /**
     * What the lines of an order's receipt had put on the shelves, taken back with the receipt, which its order cancels:
     * all of it or none. Two lines of the same goods are taken back one after the other, each reading what the other
     * left. A line that moved nothing has nothing to give back.
     *
     * @param list<Uuid> $receiptLineIds
     *
     * @throws StockMovementNotTakenBack
     */
    public function takeBackReceived(Company $company, array $receiptLineIds, ?Uuid $actorUserId, bool $costShown): void
    {
        $this->transactions->run(function () use ($company, $receiptLineIds, $actorUserId, $costShown): void {
            $received = array_merge(...\array_map(fn (Uuid $line): array => $this->movements->ofSource(StockMovement::SOURCE_RECEIPT, $line, $company->getId()), $receiptLineIds));
            if ([] === $received) {
                return;
            }
            $this->holdAsTheyStand($company, $received);
            $now = $this->clock->now();
            $reversals = [];
            /** @var array<string, array{product: Product, share: ?numeric-string, receipts: list<StockMovement>}> $products */
            $products = [];
            foreach ($received as $movement) {
                $this->standsOn($movement);
                $share = $this->costsGivenBack?->share($movement);
                $reversal = StockMovement::takenBack($movement, $actorUserId, $now, withItsReceipt: true);
                $this->movements->save($reversal);
                $reversals[] = $reversal;
                $product = $movement->getProduct();
                $products[$product->getId()->toRfc4122()] ??= ['product' => $product, 'share' => null, 'receipts' => []];
                $products[$product->getId()->toRfc4122()]['receipts'][] = $movement;
                if (null !== $share) {
                    $this->movements->saveValued(StockMovement::costGivenBack($reversal, $share));
                    $soFar = $products[$product->getId()->toRfc4122()]['share'] ?? '0';
                    $products[$product->getId()->toRfc4122()]['share'] = new Number($soFar)->add($share)->value;
                }
            }
            $this->alerts?->raise($reversals);
            foreach ($products as ['product' => $product, 'share' => $share, 'receipts' => $receipts]) {
                $this->said($company, $product, $share, $receipts, $costShown, $actorUserId);
            }
        });
    }

    /**
     * Held, then read again: a cost entered while this waited is the worth the goods leave at.
     *
     * @param list<StockMovement> $movements
     *
     * @throws StockMovementNotTakenBack when one of them was taken back already
     */
    private function holdAsTheyStand(Company $company, array $movements): void
    {
        $this->held($movements);
        $this->movements->readAgain(...$movements);
        if ([] !== $this->movements->reversalsOf(\array_map(static fn (StockMovement $movement): Uuid => $movement->getId(), $movements), $company->getId())) {
            throw new StockMovementNotTakenBack('reversed', 'This movement was already taken back.');
        }
    }

    /**
     * What taking back changed beyond the shelves, said to whoever did it: the cost of sales corrected by `$share`, and
     * the product's cost one of its `$receipts` had moved, which stays.
     *
     * @param ?numeric-string     $share
     * @param list<StockMovement> $receipts
     */
    private function said(Company $company, Product $product, ?string $share, array $receipts, bool $costShown, ?Uuid $actorUserId): void
    {
        if (null !== $share) {
            $this->effects?->said(new Effect(self::REVERSED_COST_OF_SALES, $product->getId(), ['costOfSales' => $costShown ? new Number($share)->mul(-1)->round(4)->value : null]));
        }
        $this->liveChanges->stage(new LiveChange('stock', $product->getId(), 'stock.reversed', $actorUserId, $company->getId()));
        foreach ($receipts as $receipt) {
            $cost = $this->receiptCosts?->movedBy($company, $product, $receipt->getId());
            if (null !== $cost) {
                $this->effects?->said(new Effect(self::REVERSED_COST_KEPT, $product->getId(), ['cost' => $costShown ? $cost : null]));

                return;
            }
        }
    }

    /** @return list<StockMovement> the movement, or both legs of a move */
    private function legsOf(Company $company, StockMovement $asked): array
    {
        $moveId = $asked->getSourceId();
        if (StockMovement::SOURCE_MOVE !== $asked->getSourceType() || null === $moveId) {
            return [$asked];
        }

        return $this->movements->ofSource(StockMovement::SOURCE_MOVE, $moveId, $company->getId());
    }

    /**
     * Each product's stock at each place held until the transaction ends, taken in one order, so two people taking back
     * the two legs of one move wait for each other rather than both reading enough. A serial number is held first, as a
     * receipt holds it, so a piece coming back and the same piece received are read one after the other.
     *
     * @param list<StockMovement> $legs
     */
    private function held(array $legs): void
    {
        $serials = [];
        $places = [];
        foreach ($legs as $leg) {
            if (null !== $leg->getLot() && ProductTracking::Serial === $leg->getProduct()->getTracking()) {
                $serials[$leg->getProduct()->getId()->toRfc4122().' '.$leg->getLot()->getCode()] = [$leg->getProduct()->getId(), $leg->getLot()->getCode()];
            }
            $places[$leg->getProduct()->getId()->toRfc4122().' '.$leg->getLocation()->getId()->toRfc4122()] = $leg;
        }
        ksort($serials);
        foreach ($serials as [$productId, $code]) {
            $this->lots->lock($productId, $code);
        }
        ksort($places);
        foreach ($places as $leg) {
            $this->movements->lockStockOf($leg->getProduct()->getId(), $leg->getLocation()->getId());
        }
    }

    /**
     * What stands on a movement: a count since, which replaced what was there, or goods gone since, so that taking it
     * back leaves less than nothing at its place.
     *
     * @throws StockMovementNotTakenBack
     */
    private function standsOn(StockMovement $leg): void
    {
        $product = $leg->getProduct();
        $location = $leg->getLocation();
        if ($this->movements->countedSince($product->getId(), $location->getId(), $leg->getAt(), null, $leg->getCompany()->getId())) {
            throw new StockMovementNotTakenBack('counted_since', \sprintf('%s was counted at %s since: count it again.', $product->getReference(), $location->getCode()), ['reference' => $product->getReference(), 'place' => $location->getCode()]);
        }
        $left = new Number($this->movements->onHand($product->getId(), $location->getId(), $leg->getLot()?->getId()))->sub($leg->getQuantity());
        if (-1 === $left->compare(0)) {
            throw new StockMovementNotTakenBack('below_zero', \sprintf('Goods of %s left %s since: taking it back would leave less than nothing.', $product->getReference(), $location->getCode()), ['reference' => $product->getReference(), 'place' => $location->getCode()]);
        }
    }

    /**
     * A serial number is in stock once: a loss taken back brings the piece back, which is refused while it is in stock
     * elsewhere. A move taken back nets to nothing, its other leg taking the piece away.
     *
     * @throws InvalidStockMovement
     */
    private function inStockOnce(StockMovement $movement): void
    {
        $lot = $movement->getLot();
        if (null === $lot || ProductTracking::Serial !== $movement->getProduct()->getTracking() || 1 !== new Number($movement->getQuantity())->compare(0)
            || StockMovement::SOURCE_MOVE === $movement->getReverses()?->getSourceType()) {
            return;
        }
        if (1 === new Number($this->movements->onHandOfLot($lot->getId()))->add($movement->getQuantity())->compare(1)) {
            throw new InvalidStockMovement('lot', \sprintf('The serial number %s of %s is already in stock.', $lot->getCode(), $movement->getProduct()->getReference()), reason: 'serial_in_stock', params: ['serial' => $lot->getCode(), 'reference' => $movement->getProduct()->getReference()]);
        }
    }
}
