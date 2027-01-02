<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application;

use App\Module\Inventory\Application\ReceiptCost\GoodsGoneSince;
use App\Module\Inventory\Application\ReceiptCost\ReceiptCosts;
use App\Module\Inventory\Application\ReceiptCost\StockCostSettings;
use App\Module\Inventory\Application\StockSettings\StockQuarantineSettings;
use App\Module\Inventory\Application\Watch\RaiseStockAlerts;
use App\Module\Inventory\Application\Watch\TellStockKeepers;
use App\Module\Inventory\Domain\Exception\InvalidStockMovement;
use App\Module\Inventory\Domain\Exception\StockMovementCostKnown;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Model\StockLot;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockLocationRepository;
use App\Module\Inventory\Domain\Repository\StockLotRepository;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Inventory\Domain\Service\LateCost;
use App\Module\Inventory\Domain\ValueObject\CostBasis;
use App\Module\Inventory\Domain\ValueObject\CostOnReceive;
use App\Module\Inventory\Domain\ValueObject\NamedLot;
use App\Module\Inventory\Domain\ValueObject\ReceiptDocument;
use App\Module\Inventory\Domain\ValueObject\RunningValue;
use App\Module\Inventory\Domain\ValueObject\StockLevel;
use App\Module\Inventory\Domain\ValueObject\StockLevelSearch;
use App\Module\Inventory\Domain\ValueObject\StockLossReason;
use App\Module\Inventory\Domain\ValueObject\StockMovementSearch;
use App\Module\Inventory\Domain\ValueObject\StockValue;
use App\Module\Products\Domain\Exception\InvalidProduct;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Repository\ProductCategoryRepository;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\Effect;
use App\Shared\Application\Effects;
use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use App\Shared\Application\Transactions;
use App\Shared\Domain\Service\Tree;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Tenancy\Domain\Model\Company;
use BcMath\Number;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The stock a company keeps: goods whose `article.stock_tracking` resolves on for them, their
 * category or the company. Stock is received and counted by a person at a location; a count records the difference from
 * the stock it found, in the transaction reading it. The movements are the record: no audit row repeats them, so each is
 * staged as a live change here instead.
 */
final readonly class KeepStock
{
    /** A late cost booked a share to the cost of sales, or moved the product's cost: said to whoever entered it. */
    public const string LATE_COST_ENTERED = 'stock.late_cost_entered';
    /** A count booked a difference at a place: said to whoever counted, the other keepers being told (`TellStockKeepers`). */
    public const string COUNT_DIFFERENCE = 'stock.count_difference';

    public function __construct(
        private StockMovementRepository $movements,
        private StockLotRepository $lots,
        private StockLocationRepository $locations,
        private ProductRepository $products,
        private ReadSetting $settings,
        private Transactions $transactions,
        private ClockInterface $clock,
        private LiveChanges $liveChanges,
        private GoodsGoneSince $goneSince,
        private ?RaiseStockAlerts $alerts = null,
        private ?ReceiptCosts $receiptCosts = null,
        private ?ProductCategoryRepository $productCategories = null,
        private ?CountedProducts $counted = null,
        private ?Effects $effects = null,
    ) {
    }

    /**
     * Whether stock is kept of the product. A list the database counts reads the same answer through
     * `Infrastructure/Doctrine/StockKept`, which `StockKeptTest` holds equal to this: change one, change both.
     */
    public function tracked(Product $product): bool
    {
        return self::keptOf($this->settings, $product);
    }

    /** {@see tracked()} for a reader that cannot hold the stock itself, the alerts it raises. */
    public static function keptOf(ReadSetting $settings, Product $product): bool
    {
        if (ProductKind::Goods !== $product->getDetails()->kind) {
            return false;
        }
        $context = new SettingContext($product->getCompany(), productCategoryId: $product->getCategory()?->getId(), productId: $product->getId());

        return true === $settings->value($context, 'article.stock_tracking');
    }

    /**
     * Goods arriving at a location. A product tracked by lot or serial number names the lot they came in: its code
     * opens the lot the first time it is seen, and its date fills a lot that had none. A receipt that comes with a cost
     * may move the product's own cost to the weighted average or to that cost, as the company's setting says; `$apply` is
     * the person's choice, honoured only where the setting offers one. `$importRunId` marks the receipt as a file's.
     *
     * @throws InvalidStockMovement
     */
    public function receive(Company $company, Uuid $productId, Uuid $locationId, string $quantity, ?Uuid $actorUserId, ?NamedLot $named = null, ?string $unitCost = null, ?CostBasis $apply = null, ?ReceiptDocument $document = null, bool $costToComplete = false, ?Uuid $importRunId = null): StockMovement
    {
        return $this->transactions->run(fn (): StockMovement => $this->receiptsAt($company, $productId, [['locationId' => $locationId, 'quantity' => $quantity]], $actorUserId, $named, $unitCost, $apply, $document, $costToComplete, $importRunId)[0]);
    }

    /**
     * Goods that arrived against an order to a vendor, line by line: each line a receipt of its own naming the line it
     * comes from as its source, all stored or none, then each product's cost moved once, from its last receipt, as one
     * delivery moves it. A line of goods whose stock is not kept, or ordered in another unit than their stock is counted
     * in now, moves nothing: the order records that it came. `$apply` is the person's choice of cost, honoured only where
     * the company's setting offers one.
     *
     * @param non-empty-list<OrderedGoods> $lines in the order the receipt gives them
     *
     * @return list<StockMovement> the receipts written, in the same order, without the lines that moved nothing
     *
     * @throws OrderedGoodsRefused naming the line the stock refused
     */
    public function receiveOrdered(Company $company, array $lines, ReceiptDocument $document, ?CostBasis $apply, ?Uuid $actorUserId): array
    {
        return $this->transactions->run(function () use ($company, $lines, $document, $apply, $actorUserId): array {
            $this->holdOrdered($company, $lines);
            $written = [];
            $last = [];
            foreach ($lines as $index => $line) {
                try {
                    // A sent order names what the vendor was sent; merged away since, its goods are the product kept's.
                    $product = $this->products->ofIdInCompany($line->productId, $company->getId())?->standingFor()
                        ?? throw new InvalidStockMovement('productId', 'No product of this company has this id.', reason: 'unknown_choice');
                    if (null === $this->locations->ofIdInCompany($line->locationId, $company->getId())) {
                        throw new InvalidStockMovement('locationId', 'No stock location of this company has this id.', reason: 'unknown_choice');
                    }
                    if (!$this->tracked($product) || !self::countedAsOrdered($product, $line)) {
                        continue;
                    }
                    [$receipt, $typed] = $this->receiptAt($company, $product->getId(), $line->locationId, $line->quantity, $actorUserId, $line->lot, $line->unitCost, $document, $line->costToComplete, null, $line->sourceId);
                } catch (InvalidStockMovement $refused) {
                    throw new OrderedGoodsRefused($index, $refused);
                }
                $written[] = $receipt;
                $last[$product->getId()->toRfc4122()] = [$receipt, $typed, $index];
            }
            foreach ($last as [$receipt, $typed, $index]) {
                try {
                    $this->moveCost($company, $receipt->getProduct(), $receipt, $typed, $apply, $actorUserId);
                } catch (InvalidStockMovement $refused) {
                    throw new OrderedGoodsRefused($index, $refused);
                }
            }

            return $written;
        });
    }

    /**
     * Whether some of the goods received move no stock though theirs is kept, being ordered in another unit than it.
     *
     * @param list<OrderedGoods> $lines
     */
    public function leavesOrderedOut(Company $company, array $lines): bool
    {
        return array_any($lines, function (OrderedGoods $line) use ($company): bool {
            $product = $this->products->ofIdInCompany($line->productId, $company->getId())?->standingFor();

            return null !== $product && $this->tracked($product) && !self::countedAsOrdered($product, $line);
        });
    }

    /** No unit converts into another: goods ordered in one say nothing of a stock counted in another since. */
    private static function countedAsOrdered(Product $product, OrderedGoods $line): bool
    {
        return $product->getUnit()->getId()->equals($line->unitId);
    }

    /**
     * What the lines receive is held before any is written, the lots first and then the stocks, each in one order whatever
     * the lines': two deliveries naming the same goods the other way round wait for one another instead of each holding
     * what the other needs. A line whose goods are unknown, not kept or counted otherwise holds nothing: it is refused or passed over in its turn.
     *
     * @param non-empty-list<OrderedGoods> $lines
     *
     * @throws OrderedGoodsRefused naming the line whose lot code is no code
     */
    private function holdOrdered(Company $company, array $lines): void
    {
        $lots = [];
        $products = [];
        foreach ($lines as $index => $line) {
            $product = $this->products->ofIdInCompany($line->productId, $company->getId())?->standingFor();
            if (null === $product || !$this->tracked($product) || !self::countedAsOrdered($product, $line)) {
                continue;
            }
            $products[$product->getId()->toRfc4122()] = $product->getId();
            if (null !== $line->lot && ProductTracking::None !== $product->getTracking()) {
                try {
                    $code = StockLot::code($line->lot->code);
                } catch (InvalidStockMovement $refused) {
                    throw new OrderedGoodsRefused($index, $refused);
                }
                $lots[$product->getId()->toRfc4122().' '.$code] = [$product->getId(), $code];
            }
        }
        ksort($lots);
        ksort($products);
        foreach ($lots as [$productId, $code]) {
            $this->lots->lock($productId, $code);
        }
        foreach ($products as $productId) {
            $this->movements->lockValueOf($productId);
        }
    }

    /**
     * One delivery shared out over several places of a company, each place with its own quantity: one receipt per place,
     * stored whole or not at all, so the total on the shelves is always the sum of the movements and never half of
     * a delivery. Every place is checked before any is written, and a place may appear once.
     *
     * @param list<array{locationId: Uuid, quantity: string}> $parts in the order the person gave them
     *
     * @return list<StockMovement> the receipts, in the same order
     *
     * @throws InvalidStockMovement
     */
    public function receiveSplit(Company $company, Uuid $productId, array $parts, ?Uuid $actorUserId, ?NamedLot $named = null, ?string $unitCost = null, ?CostBasis $apply = null, ?ReceiptDocument $document = null, bool $costToComplete = false): array
    {
        $this->placesOnce($company, $productId, $parts, 'A receipt needs at least one place.', 'A place may appear once in a receipt: add its quantities together.');

        return $this->transactions->run(fn (): array => $this->receiptsAt($company, $productId, $parts, $actorUserId, $named, $unitCost, $apply, $document, $costToComplete));
    }

    /**
     * Every place of a split movement checked before any is written: at least one, each the company's and tracked for
     * the product, none twice.
     *
     * @param list<array{locationId: Uuid, quantity: string}> $parts
     *
     * @phpstan-assert non-empty-list<array{locationId: Uuid, quantity: string}> $parts
     *
     * @throws InvalidStockMovement
     */
    private function placesOnce(Company $company, Uuid $productId, array $parts, string $none, string $twice): void
    {
        if ([] === $parts) {
            throw new InvalidStockMovement('parts', $none, reason: 'places_required');
        }
        $seen = [];
        foreach ($parts as $part) {
            $key = $part['locationId']->toRfc4122();
            if (isset($seen[$key])) {
                throw new InvalidStockMovement('locationId', $twice, reason: 'location_twice');
            }
            $seen[$key] = true;
            $this->trackedAt($company, $productId, $part['locationId']);
        }
    }

    /**
     * The receipts of one delivery, then the product's cost moved once, from the last of them: a delivery put away on
     * several shelves is one arrival, and a cost moved per shelf would leave a history row for every figure on the way
     * (audit 2026-10-06, E-12). The live change is one per product already, staged once per transaction.
     *
     * @param non-empty-list<array{locationId: Uuid, quantity: string}> $parts
     *
     * @return non-empty-list<StockMovement>
     *
     * @throws InvalidStockMovement
     */
    private function receiptsAt(Company $company, Uuid $productId, array $parts, ?Uuid $actorUserId, ?NamedLot $named, ?string $unitCost, ?CostBasis $apply, ?ReceiptDocument $document, bool $costToComplete, ?Uuid $importRunId = null): array
    {
        $written = [];
        $typed = null;
        foreach ($parts as $part) {
            [$written[], $typed] = $this->receiptAt($company, $productId, $part['locationId'], $part['quantity'], $actorUserId, $named, $unitCost, $document, $costToComplete, $importRunId);
        }
        $last = $written[\count($written) - 1];
        $this->moveCost($company, $last->getProduct(), $last, $typed, $apply, $actorUserId);

        return $written;
    }

    /**
     * @return array{StockMovement, numeric-string|null} the receipt, and the cost it came with, none when nobody typed one
     *
     * @throws InvalidStockMovement
     */
    private function receiptAt(Company $company, Uuid $productId, Uuid $locationId, string $quantity, ?Uuid $actorUserId, ?NamedLot $named, ?string $unitCost, ?ReceiptDocument $document, bool $costToComplete, ?Uuid $importRunId, ?Uuid $sourceId = null): array
    {
        [$product, $location] = $this->trackedAt($company, $productId, $locationId);
        $lot = $this->lotFor($product, $named, true);
        $movement = StockMovement::receipt($product, $location, $quantity, $actorUserId, $this->clock->now(), $lot, $unitCost, $document, $costToComplete, $sourceId);
        if (null !== $importRunId) {
            $movement->importedBy($importRunId);
        }
        // Read before saving: a receipt typed with no cost is valued at the average when it is saved, and that
        // figure is not a price anybody typed.
        $typed = $movement->getUnitCost();
        $this->inStockOnce($movement);
        $this->save($movement);
        $this->liveChanges->stage(new LiveChange('stock', $product->getId(), 'stock.received', $actorUserId, $company->getId()));

        return [$movement, $typed];
    }

    /**
     * A cost reader enters the cost of a receipt left « à compléter » by someone who could not read costs (docs/SPEC.md
     * § 7, audit 2026-10-06 C challenge 9): the receipt is worth that from then on, and the product's cost moves as the
     * company's setting says, as it would have on the receipt.
     *
     * @throws StockMovementNotFound
     * @throws StockMovementCostKnown
     * @throws InvalidStockMovement
     */
    public function enterCost(Company $company, Uuid $movementId, string $unitCost, ?CostBasis $apply, ?Uuid $actorUserId): StockMovement
    {
        return $this->transactions->run(function () use ($company, $movementId, $unitCost, $apply, $actorUserId): StockMovement {
            $receipt = $this->movements->ofIdInCompany($movementId, $company->getId()) ?? throw new StockMovementNotFound();
            $this->holdReceipt($receipt);
            $before = RunningValue::of($this->movements->valuedTotalsBefore($receipt));
            $provisional = $receipt->value();
            $receipt->costEntered($unitCost, $before, $actorUserId);
            $this->movements->saveValued($receipt);
            $sold = $this->soldShare($receipt, $provisional, $before);
            if (null !== $sold) {
                $this->movements->saveValued(StockMovement::costOfSalesCorrection($receipt, $sold, $actorUserId, $this->clock->now()));
            }

            return $this->costMoved($company, $receipt, $sold, $apply, $actorUserId, 'stock.cost_entered');
        });
    }

    /**
     * A cost reader puts right the cost a receipt was given wrong (`Application/ReceiptCost/CorrectReceiptCost`, which
     * holds the receipt and checks it first): the same split as a cost entered late, and a movement always written beside
     * it, so the cost it replaces and who typed it stay.
     *
     * @throws StockMovementCostKnown
     * @throws InvalidStockMovement
     */
    public function putCostRight(Company $company, StockMovement $receipt, string $unitCost, ?CostBasis $apply, ?Uuid $actorUserId): StockMovement
    {
        return $this->transactions->run(function () use ($company, $receipt, $unitCost, $apply, $actorUserId): StockMovement {
            $before = RunningValue::of($this->movements->valuedTotalsBefore($receipt));
            [$had, $replaced, $typedBy] = [$receipt->value(), $receipt->getUnitCost(), $receipt->getCostTypedBy()];
            $receipt->costPutRight($unitCost, $before, $actorUserId);
            $this->movements->saveValued($receipt);
            $sold = $this->soldShare($receipt, $had, $before);
            $rank = 1 + \count(array_filter($this->movements->ofSource(StockMovement::SOURCE_COST_CORRECTION, $receipt->getId(), $company->getId()), static fn (StockMovement $each): bool => $each->putsCostRight()));
            $this->movements->saveValued(StockMovement::costCorrection($receipt, $rank, $replaced, $typedBy, $sold, $actorUserId, $this->clock->now()));

            return $this->costMoved($company, $receipt, $sold, $apply, $actorUserId, 'stock.cost_corrected');
        });
    }

    /**
     * Holds the stock of a receipt's product before anything of its cost is decided: while this waited, somebody else may
     * have given it a cost or taken it back, and what they wrote is read once the stock is ours. The caller is inside the
     * transaction that will write.
     *
     * @throws StockMovementCostKnown
     */
    public function holdReceipt(StockMovement $receipt): void
    {
        $product = $receipt->getProduct();
        $this->movements->lockValueOf($product->getId());
        $this->movements->readAgain($receipt);
        // A receipt taken back was taken back at the worth it was given: a cost given now would move it alone.
        if ($this->movements->isTakenBack($receipt)) {
            throw new StockMovementCostKnown('A receipt taken back takes no cost.', 'receipt_taken_back');
        }
        // Its goods are the kept product's since the merge, carried at what they were worth: nothing of them is left here.
        $kept = $this->movements->keptInsteadOf($product);
        if (null !== $kept) {
            throw new StockMovementCostKnown(\sprintf('The goods of %s are %s\'s since the merge.', $product->getReference(), $kept), 'receipt_product_merged', ['reference' => $product->getReference(), 'kept' => $kept]);
        }
    }

    /**
     * What a receipt's cost given afterwards does beyond the receipt: the product's own cost moves as the company's
     * setting says, and what was booked or moved is said, never silent.
     *
     * @param numeric-string|null $sold what went to the cost of sales
     *
     * @throws InvalidStockMovement
     */
    private function costMoved(Company $company, StockMovement $receipt, ?string $sold, ?CostBasis $apply, ?Uuid $actorUserId, string $change): StockMovement
    {
        $product = $receipt->getProduct();
        $costBefore = $product->getDetails()->costPrice;
        $this->moveCost($company, $product, $receipt, $receipt->getUnitCost(), $apply, $actorUserId);
        $cost = $product->getDetails()->costPrice;
        if (null !== $sold || $cost !== $costBefore) {
            $this->effects?->said(new Effect(self::LATE_COST_ENTERED, $product->getId(), [
                'costOfSales' => null === $sold ? null : new Number($sold)->round(4)->value,
                'costBefore' => $costBefore,
                'cost' => $cost,
            ]));
        }
        $this->liveChanges->stage(new LiveChange('stock', $product->getId(), $change, $actorUserId, $company->getId()));

        return $receipt;
    }

    /**
     * What the cost given changed, split (docs/SPEC.md § 7, the B-F4 ruling): the share that went with the goods gone
     * since the receipt, to be booked today against the cost of sales, so the stock left is worth what it cost and the
     * average the product cost may move to is that cost, not the whole difference crowded onto what remains.
     *
     * @param numeric-string $had what the receipt was worth before
     *
     * @return numeric-string|null none when no goods had gone
     */
    private function soldShare(StockMovement $receipt, string $had, RunningValue $before): ?string
    {
        $difference = new Number($receipt->value())->sub($had)->value;

        return LateCost::soldShare($difference, new Number($before->quantity)->add($receipt->getQuantity())->value, $this->goneSince->receipt($receipt));
    }

    /**
     * @param numeric-string|null $typed the cost the receipt came with, none when nobody typed one
     *
     * @throws InvalidStockMovement
     */
    private function moveCost(Company $company, Product $product, StockMovement $receipt, ?string $typed, ?CostBasis $asked, ?Uuid $actorUserId): void
    {
        if (null === $this->receiptCosts || null === $typed) {
            return;
        }
        $context = new SettingContext($company, productCategoryId: $product->getCategory()?->getId(), productId: $product->getId());
        $mode = StockCostSettings::modeOf($this->settings->value($context, StockCostSettings::COST_ON_RECEIVE));
        $basis = match ($mode) {
            CostOnReceive::Suggest => $asked,
            CostOnReceive::Average => CostBasis::Average,
            CostOnReceive::Last => CostBasis::Last,
            CostOnReceive::Manual => null,
        };
        // Entered after a later receipt brought its own cost, this one is not the last paid; asked, a person picks it still.
        if (null === $basis || (CostOnReceive::Last === $mode && $this->paidSince($product, $receipt))) {
            return;
        }
        $cost = CostBasis::Last === $basis ? $typed : $this->movements->averageCostOf($product);
        if (null !== $cost) {
            try {
                $this->receiptCosts->received($company, $product, $cost, $receipt->getId(), $actorUserId);
            } catch (InvalidProduct $refused) {
                throw new InvalidStockMovement('unitCost', $refused->getMessage(), $refused, $refused->reason, $refused->params);
            }
        }
    }

    /** Whether a receipt after this one came with a cost somebody typed. */
    private function paidSince(Product $product, StockMovement $receipt): bool
    {
        $last = $this->movements->lastTypedCostOf($product);

        return null !== $last && $last->at > $receipt->getAt();
    }

    /**
     * What a person found at a location; of one lot, for a tracked product, which a count may be the first to see.
     *
     * A file's count (`$importRunId`) is marked as the file's and raises no alert of its own: the file raises them once,
     * over all it counted, when it is committed (docs/SPEC.md § 7, 2026-10-09 10:40 (10)).
     *
     * @throws InvalidStockMovement
     */
    public function count(Company $company, Uuid $productId, Uuid $locationId, string $counted, ?Uuid $actorUserId, ?NamedLot $named = null, ?Uuid $importRunId = null): StockMovement
    {
        return $this->transactions->run(fn (): StockMovement => $this->countsAt($company, $productId, [['locationId' => $locationId, 'quantity' => $counted]], $actorUserId, $named, $importRunId)[0]);
    }

    /**
     * What was found at several places of a company, each place with its own quantity, as an opening count is taken:
     * one count per place, stored whole or not at all, so a count refused at one place moves no other. Each part is
     * what was found there, not a share of a total. Every place is checked before any is written, and a place may
     * appear once.
     *
     * @param list<array{locationId: Uuid, quantity: string}> $parts in the order the person gave them
     *
     * @return list<StockMovement> the counts, in the same order
     *
     * @throws InvalidStockMovement
     */
    public function countSplit(Company $company, Uuid $productId, array $parts, ?Uuid $actorUserId, ?NamedLot $named = null): array
    {
        $this->placesOnce($company, $productId, $parts, 'A count needs at least one place.', 'A place may appear once in a count: count it as one.');

        return $this->transactions->run(fn (): array => $this->countsAt($company, $productId, $parts, $actorUserId, $named));
    }

    /**
     * The counts of every place, then the alerts raised once over all of them: five missing on the floor and found on
     * the rack is no fall, which judging the floor before the rack is written would announce (audit 2026-10-06, N-e).
     *
     * @param non-empty-list<array{locationId: Uuid, quantity: string}> $parts
     *
     * @return non-empty-list<StockMovement>
     *
     * @throws InvalidStockMovement
     */
    private function countsAt(Company $company, Uuid $productId, array $parts, ?Uuid $actorUserId, ?NamedLot $named, ?Uuid $importRunId = null): array
    {
        $written = [];
        foreach ($parts as $part) {
            $written[] = $this->countAt($company, $productId, $part['locationId'], $part['quantity'], $actorUserId, $named, $importRunId);
        }
        if (null === $importRunId) {
            $this->alerts?->raise($written);
        }

        return $written;
    }

    /** @throws InvalidStockMovement */
    private function countAt(Company $company, Uuid $productId, Uuid $locationId, string $counted, ?Uuid $actorUserId, ?NamedLot $named, ?Uuid $importRunId): StockMovement
    {
        [$product, $location] = $this->trackedAt($company, $productId, $locationId);
        $lot = $this->lotFor($product, $named, true);
        $this->movements->lockStockOf($product->getId(), $location->getId());
        $movement = StockMovement::count($product, $location, $counted, $this->movements->onHand($product->getId(), $locationId, $lot?->getId()), $actorUserId, $this->clock->now(), $lot);
        if (null !== $importRunId) {
            $movement->importedBy($importRunId);
        }
        $this->inStockOnce($movement);
        $this->save($movement);
        $this->counted?->counted($company, $product, $actorUserId);
        // A file's counts are said once for the file, by its report.
        if (null === $importRunId && 0 !== new Number($movement->getQuantity())->compare(0)) {
            $this->effects?->said(new Effect(self::COUNT_DIFFERENCE, $product->getId(), ['difference' => $movement->getQuantity(), 'location' => $location->getCode()]));
        }
        $this->liveChanges->stage(new LiveChange('stock', $product->getId(), 'stock.counted', $actorUserId, $company->getId()));

        return $movement;
    }

    /**
     * Goods taken out of one location and into another, as one operation (§ 7 2026-09-19 23:25). The source stock is
     * locked before it is read, as a count does, so two moves of the same goods cannot both find enough there and
     * between them take out more than exists.
     *
     * @return array{StockMovement, StockMovement} what left, then what arrived
     *
     * @throws InvalidStockMovement
     */
    public function move(Company $company, Uuid $productId, Uuid $fromLocationId, Uuid $toLocationId, string $quantity, ?Uuid $actorUserId, ?NamedLot $named = null): array
    {
        return $this->transactions->run(function () use ($company, $productId, $fromLocationId, $toLocationId, $quantity, $actorUserId, $named): array {
            [$product, $from] = $this->trackedAt($company, $productId, $fromLocationId);
            $to = $this->locations->ofIdInCompany($toLocationId, $company->getId())
                ?? throw new InvalidStockMovement('toLocationId', 'No stock location of this company has this id.', reason: 'unknown_choice');
            // A move carries goods that are there, so it names a lot that exists; it never opens one.
            $lot = $this->lotFor($product, $named, false);
            $this->movements->lockStockOf($product->getId(), $from->getId());
            [$out, $in] = StockMovement::move($product, $from, $to, $quantity, $actorUserId, $this->clock->now(), $lot);
            // What arrives is the amount asked for, positive; what leaves is its negative. Read the source AFTER the
            // lock, so what is compared is what no other transaction can be taking at the same time.
            $onHand = $this->movements->onHand($product->getId(), $fromLocationId, $lot?->getId());
            if (1 === new Number($in->getQuantity())->compare(new Number($onHand))) {
                throw new InvalidStockMovement('quantity', \sprintf('Only %s is at that location.', $onHand), reason: 'above_on_hand', params: ['quantity' => new Number($onHand)->round($product->getUnit()->getDecimals())->value]);
            }
            $this->movements->save($out, $in);
            // Inside one establishment a move changes no total, but one into quarantine takes goods off what can be sold.
            $this->alerts?->raise([$out, $in]);
            // One move is one change: the stock of this product moved, once.
            $this->liveChanges->stage(new LiveChange('stock', $product->getId(), 'stock.moved', $actorUserId, $company->getId()));

            return [$out, $in];
        });
    }

    /**
     * Goods written off with the reason they left under (§ 7 2026-09-19 23:25). The source stock is locked before it
     * is read, as a move does, so two losses cannot both find enough there. An expired lot may be written off: that
     * is the reason it exists, and no one is let to deliver it by that.
     *
     * @throws InvalidStockMovement
     */
    public function writeOff(Company $company, Uuid $productId, Uuid $locationId, string $quantity, StockLossReason $reason, ?string $note, ?Uuid $actorUserId, ?NamedLot $named = null): StockMovement
    {
        return $this->transactions->run(function () use ($company, $productId, $locationId, $quantity, $reason, $note, $actorUserId, $named): StockMovement {
            [$product, $location] = $this->trackedAt($company, $productId, $locationId);
            $lot = $this->lotFor($product, $named, false);
            $this->movements->lockStockOf($product->getId(), $location->getId());
            $movement = StockMovement::loss($product, $location, $quantity, $reason, $note, $actorUserId, $this->clock->now(), $lot);
            $onHand = $this->movements->onHand($product->getId(), $locationId, $lot?->getId());
            if (1 === new Number(new Number($movement->getQuantity())->mul(-1)->value)->compare(new Number($onHand))) {
                throw new InvalidStockMovement('quantity', \sprintf('Only %s is at that location.', $onHand), reason: 'above_on_hand', params: ['quantity' => new Number($onHand)->round($product->getUnit()->getDecimals())->value]);
            }
            $this->movements->save($movement);
            $this->alerts?->raise([$movement]);
            $this->liveChanges->stage(new LiveChange('stock', $product->getId(), 'stock.written_off', $actorUserId, $company->getId()));

            return $movement;
        });
    }

    /**
     * Lets an expired lot leave after all (docs/SPEC.md § 7, 2026-09-23 02:40): a person looked at the goods and
     * decided, and the lot keeps who and when. Its day is the company's.
     *
     * @throws StockLotNotFound
     * @throws InvalidStockMovement
     */
    public function release(Company $company, Uuid $lotId, Uuid $actorUserId): StockLot
    {
        return $this->transactions->run(function () use ($company, $lotId, $actorUserId): StockLot {
            $lot = $this->lots->heldOfIdInCompany($lotId, $company->getId()) ?? throw new StockLotNotFound();
            $now = $this->clock->now();
            if ($lot->release($actorUserId, $now, $now->setTimezone(new \DateTimeZone($company->getTimezone())))) {
                $this->lots->save($lot);
                $this->liveChanges->stage(new LiveChange('stock', $lot->getProduct()->getId(), 'stock.lot_released', $actorUserId, $company->getId()));
            }

            return $lot;
        });
    }

    /**
     * What the stock of each product is worth, at the weighted average of what came in; what has no recorded cost is
     * estimated at the product's cost price now.
     *
     * @return list<StockValue>
     */
    public function valuation(Company $company): array
    {
        $values = $this->movements->valuation($company->getId());
        $costs = [];
        foreach ($this->products->ofIdsInCompany(\array_map(static fn (StockValue $value): Uuid => $value->productId, $values), $company->getId()) as $product) {
            $costs[$product->getId()->toRfc4122()] = $product->getDetails()->costPrice;
        }

        return \array_map(static fn (StockValue $value): StockValue => $value->estimatedAt($costs[$value->productId->toRfc4122()] ?? null), $values);
    }

    /**
     * What is on hand of each product asked for, wherever it is, what waits in quarantine as the company counts it;
     * products of another company are never counted.
     *
     * @param list<Uuid> $productIds
     *
     * @return array<string, numeric-string> by the product's id
     */
    public function totalsOf(Company $company, array $productIds): array
    {
        return $this->movements->totalsOf($company->getId(), $productIds, StockQuarantineSettings::counted($this->settings, $company));
    }

    /**
     * One page of the same, searched, narrowed and sorted by the database.
     *
     * @return Page<StockLevel>
     */
    public function searchLevels(Company $company, StockLevelSearch $search, PageRequest $page): Page
    {
        return $this->movements->searchLevels($company->getId(), $this->widenedLevels($company, $search), $page);
    }

    /**
     * One page of a company's movements, narrowed and ordered as the list asked (docs/SPEC.md row 55 (b)).
     *
     * This replaced a reader that answered the latest two hundred for the browser to cut up: a company past that cap
     * simply stopped seeing its older history, and no amount of paging in the browser can show what was never sent.
     *
     * @return Page<StockMovement>
     */
    public function searchMovements(Company $company, StockMovementSearch $search, PageRequest $page): Page
    {
        return $this->movements->searchMovements($company->getId(), $this->withSublocations($company, $search), $page);
    }

    /**
     * Which movements of a page took their place below zero with no count there since, « Sorties sans stock »
     * (Decisions Log 2026-10-28 00:13): each row says it, so a row is filtered on screen as the list filters it.
     *
     * @param list<StockMovement> $movements
     *
     * @return list<string> their ids
     */
    public function soldWithoutStock(Company $company, array $movements): array
    {
        return $this->movements->soldWithoutStockAmong($company->getId(), $movements);
    }

    /**
     * A stock list's location and product category picks, each widened to what sits under it (docs/SPEC.md § 7, row 197).
     * Without the catalogue's categories (a test that builds this use case by hand), a category stands for itself alone.
     */
    private function widenedLevels(Company $company, StockLevelSearch $search): StockLevelSearch
    {
        if ([] === $search->locations && [] === $search->categories) {
            return $search;
        }
        $locations = $search->locations;
        if ([] !== $locations) {
            $parents = [];
            foreach ($this->locations->ofCompany($company->getId()) as $location) {
                $parents[$location->getId()->toRfc4122()] = $location->getParent()?->getId()->toRfc4122();
            }
            $locations = Tree::withDescendants($locations, $parents);
        }
        $categories = $search->categories;
        if ([] !== $categories && null !== $this->productCategories) {
            $parents = [];
            foreach ($this->productCategories->ofCompany($company->getId()) as $category) {
                $parents[$category->getId()->toRfc4122()] = $category->getParent()?->getId()->toRfc4122();
            }
            $categories = Tree::withDescendants($categories, $parents);
        }

        return $search->widened($locations, $categories);
    }

    /**
     * A location picked stands for itself and every location under it (docs/SPEC.md § 7, row 197): the site lists what
     * moved on its racks. The list and its file both ask through here. A company's locations are read whole, as the
     * location screens read them; one of another company stands for itself alone, which matches no row of this one.
     */
    private function withSublocations(Company $company, StockMovementSearch $search): StockMovementSearch
    {
        if ([] === $search->locations) {
            return $search;
        }
        $parents = [];
        foreach ($this->locations->ofCompany($company->getId()) as $location) {
            $parents[$location->getId()->toRfc4122()] = $location->getParent()?->getId()->toRfc4122();
        }

        return $search->withLocations(Tree::withDescendants($search->locations, $parents));
    }

    /**
     * The lot a movement names, found by its code under a lock on that code, and opened when it may be: a receipt or a
     * count meets new goods, a move only carries what is there. Named for an untracked product, it is refused here
     * rather than dropped, so a person who typed a lot learns the product keeps none.
     *
     * @throws InvalidStockMovement
     */
    private function lotFor(Product $product, ?NamedLot $named, bool $mayOpen): ?StockLot
    {
        if (null === $named) {
            return null;
        }
        if (ProductTracking::None === $product->getTracking()) {
            throw new InvalidStockMovement('lot', \sprintf('The product %s is not tracked by lot or serial number: its stock names no lot.', $product->getReference()), reason: 'lot_not_tracked');
        }
        $code = StockLot::code($named->code);
        $this->lots->lock($product->getId(), $code);
        $lot = $this->lots->ofCode($product->getId(), $code);
        if (null !== $lot) {
            $lot->dated($named->expiresOn);

            return $lot;
        }
        if (!$mayOpen) {
            throw new InvalidStockMovement('lotCode', \sprintf('%s has no lot %s: goods enter a lot by a receipt or a count.', $product->getReference(), $code), reason: 'unknown_lot', params: ['reference' => $product->getReference(), 'lot' => $code]);
        }

        return StockLot::open($product, $code, $named->expiresOn, $this->clock->now());
    }

    /**
     * A serial number is one piece, so it is in stock once across the company whatever the locations say: checked
     * under the lock on its code, which every movement naming it takes first.
     *
     * @throws InvalidStockMovement
     */
    private function inStockOnce(StockMovement $movement): void
    {
        $lot = $movement->getLot();
        if (null === $lot || ProductTracking::Serial !== $movement->getProduct()->getTracking()) {
            return;
        }
        if (1 === new Number($this->movements->onHandOfLot($lot->getId()))->add($movement->getQuantity())->compare(1)) {
            throw new InvalidStockMovement('lot', \sprintf('The serial number %s of %s is already in stock.', $lot->getCode(), $movement->getProduct()->getReference()), reason: 'serial_in_stock', params: ['serial' => $lot->getCode(), 'reference' => $movement->getProduct()->getReference()]);
        }
    }

    /** The movement, with its lot first when it names one: a lot is written with the first goods that enter it. */
    private function save(StockMovement $movement): void
    {
        $lot = $movement->getLot();
        if (null !== $lot) {
            $this->lots->save($lot);
        }
        $this->movements->save($movement);
    }

    /**
     * The product goods of `$productId` are kept under, and the location: a product merged away holds nothing, what
     * arrives, is counted or moves for it is the product kept's.
     *
     * @return array{Product, StockLocation}
     */
    private function trackedAt(Company $company, Uuid $productId, Uuid $locationId): array
    {
        $product = $this->products->ofIdInCompany($productId, $company->getId())?->standingFor()
            ?? throw new InvalidStockMovement('productId', 'No product of this company has this id.', reason: 'unknown_choice');
        if (!$this->tracked($product)) {
            throw new InvalidStockMovement('productId', \sprintf('No stock is kept of %s: only goods whose stock tracking is on are kept.', $product->getReference()), reason: 'not_stocked');
        }
        $location = $this->locations->ofIdInCompany($locationId, $company->getId())
            ?? throw new InvalidStockMovement('locationId', 'No stock location of this company has this id.', reason: 'unknown_choice');

        return [$product, $location];
    }
}
