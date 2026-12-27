<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\Reversal;

use App\Module\Inventory\Application\ReceiptCost\ReceiptCosts;
use App\Module\Inventory\Application\StockMovementNotFound;
use App\Module\Inventory\Application\Watch\RaiseStockAlerts;
use App\Module\Inventory\Domain\Exception\InvalidStockMovement;
use App\Module\Inventory\Domain\Exception\StockMovementNotTakenBack;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockLotRepository;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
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

    public function __construct(
        private StockMovementRepository $movements,
        private StockLotRepository $lots,
        private Transactions $transactions,
        private ClockInterface $clock,
        private LiveChanges $liveChanges,
        private ?RaiseStockAlerts $alerts = null,
        private ?ReceiptCosts $receiptCosts = null,
        private ?Effects $effects = null,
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
            $this->held($legs);
            // A cost entered while this waited is the worth the goods leave at.
            $this->movements->readAgain(...$legs);
            $reversed = $this->movements->reversalsOf(array_map(static fn (StockMovement $leg): Uuid => $leg->getId(), $legs), $company->getId());
            if ([] !== $reversed) {
                throw new StockMovementNotTakenBack('reversed', 'This movement was already taken back.');
            }
            $now = $this->clock->now();
            $reversals = [];
            $answer = null;
            foreach ($legs as $leg) {
                $this->standsOn($leg);
                $reversal = StockMovement::takenBack($leg, $actorUserId, $now);
                $this->inStockOnce($reversal);
                $reversals[] = $reversal;
                if ($leg->getId()->equals($asked->getId())) {
                    $answer = $reversal;
                }
            }
            $this->movements->save(...$reversals);
            $this->alerts?->raise($reversals);
            $product = $asked->getProduct();
            $this->liveChanges->stage(new LiveChange('stock', $product->getId(), 'stock.reversed', $actorUserId, $company->getId()));
            if (StockMovement::SOURCE_RECEIPT === $asked->getSourceType()) {
                $cost = $this->receiptCosts?->movedBy($company, $product, $asked->getId());
                if (null !== $cost) {
                    $this->effects?->said(new Effect(self::REVERSED_COST_KEPT, $product->getId(), ['cost' => $costShown ? $cost : null]));
                }
            }

            return $answer ?? throw new \LogicException('The movement asked for is one of its own legs.');
        });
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
        $places = [];
        foreach ($legs as $leg) {
            if (null !== $leg->getLot() && ProductTracking::Serial === $leg->getProduct()->getTracking()) {
                $this->lots->lock($leg->getProduct()->getId(), $leg->getLot()->getCode());
            }
            $places[$leg->getProduct()->getId()->toRfc4122().' '.$leg->getLocation()->getId()->toRfc4122()] = $leg;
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
            throw new StockMovementNotTakenBack('counted_since', \sprintf('%s was counted at %s since: count it again.', $product->getReference(), $location->getCode()));
        }
        $left = new Number($this->movements->onHand($product->getId(), $location->getId(), $leg->getLot()?->getId()))->sub($leg->getQuantity());
        if (-1 === $left->compare(0)) {
            throw new StockMovementNotTakenBack('below_zero', \sprintf('Goods of %s left %s since: taking it back would leave less than nothing.', $product->getReference(), $location->getCode()));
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
