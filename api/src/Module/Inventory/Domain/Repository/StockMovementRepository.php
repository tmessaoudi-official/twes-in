<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Domain\Repository;

use App\Module\Inventory\Domain\Exception\InvalidStockMovement;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\ValueObject\LotOnHand;
use App\Module\Inventory\Domain\ValueObject\StockLevel;
use App\Module\Inventory\Domain\ValueObject\StockLevelSearch;
use App\Module\Inventory\Domain\ValueObject\StockMovementSearch;
use App\Module\Inventory\Domain\ValueObject\StockValue;
use App\Module\Inventory\Domain\ValueObject\TypedCost;
use App\Module\Products\Domain\Model\Product;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use Symfony\Component\Uid\Uuid;

interface StockMovementRepository
{
    /**
     * Stores the movements together. A movement that came with no cost is valued here, at the weighted average of what
     * its product's stock was valued at (its cost price when none is), so no writer of stock can forget to value it. A
     * product merged away holds nothing from its merge on, which is checked here under its lock: a writer that found it
     * before the merge was saved is refused rather than leave goods on it.
     *
     * @throws InvalidStockMovement
     */
    public function save(StockMovement ...$movements): void;

    /**
     * Holds every stock of a product, wherever it is, until the current transaction ends: the lock saving a movement of
     * it takes first, so nothing of it moves while a merge carries what it holds.
     */
    public function lockValueOf(Uuid $productId): void;

    /**
     * What the stock of each product of the company is worth, those holding nothing left out.
     *
     * @return list<StockValue>
     */
    public function valuation(Uuid $companyId): array;

    /**
     * The quantity and the worth of the product's movements that carry a cost, signed: what its average is made of.
     *
     * @return array{quantity: numeric-string, amount: numeric-string}
     */
    public function valuedTotalsOf(Product $product): array;

    /**
     * The same totals over the product's movements before this one, under the product's lock: the stock a receipt
     * whose cost comes later met when it came in.
     *
     * @return array{quantity: numeric-string, amount: numeric-string}
     */
    public function valuedTotalsBefore(StockMovement $movement): array;

    /**
     * The product's movements that carry a cost after this one, in the order they were valued: what a late receipt cost
     * met once it came in.
     *
     * @return list<StockMovement>
     */
    public function valuedAfter(StockMovement $movement): array;

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?StockMovement;

    /**
     * Reads these movements again as they stand now, replacing what was read before their stock was held: a receipt's
     * cost may have been entered while this transaction waited for the lock. Asked once it is held, before anything of
     * them is changed.
     */
    public function readAgain(StockMovement ...$movements): void;

    /** Writes a movement already valued as it now is, without valuing it again: a receipt whose cost came later. */
    public function saveValued(StockMovement $movement): void;

    /**
     * What credit notes have already returned of an invoice's sale.
     *
     * @return list<StockMovement>
     */
    public function ofReversing(Uuid $invoiceId, Uuid $companyId): array;

    /**
     * The cost on the latest receipt of the product that came with one typed and still stands, neither it nor the import
     * that brought it taken back; none when no receipt did.
     */
    public function lastTypedCostOf(Product $product): ?TypedCost;

    /**
     * What one unit of the product is worth, the weighted average of the movements that carry a cost, or its cost price
     * while none does; null when it has neither.
     *
     * @return numeric-string|null four decimals
     */
    public function averageCostOf(Product $product): ?string;

    /** @return list<StockMovement> what one document moved in a company, in the order it was written */
    public function ofSource(string $sourceType, Uuid $sourceId, Uuid $companyId): array;

    /** @return list<StockMovement> what one import's file moved in a company, in the order it was written */
    public function ofImportRun(Uuid $runId, Uuid $companyId): array;

    /**
     * What one import's file moved of each product it took some of, every movement of such a product in the order it
     * was written: all a fall can be found in, as stock falls only where something was taken.
     *
     * @return list<StockMovement>
     */
    public function ofImportRunWhereAProductFell(Uuid $runId, Uuid $companyId): array;

    /**
     * How many counts one import's file wrote, and how many of them found another quantity than was there.
     *
     * @return array{counted: int, differences: int}
     */
    public function countsOfImportRun(Uuid $runId, Uuid $companyId): array;

    /**
     * Whether goods came in or went out of that place by anything but a count — a receipt, a sale, a delivery, a move —
     * at or after the latest count there, or at all when it was never counted. A count taken before them, imported
     * now, would erase them.
     */
    public function movedSinceLastCount(Uuid $productId, Uuid $locationId, Uuid $companyId): bool;

    /**
     * Whether the place was counted at or after that moment, by a count no import named `$exceptRunId` wrote (any count,
     * when none is named): what a count found replaced what was there before it, so nothing written before it is taken
     * back over it.
     */
    public function countedSince(Uuid $productId, Uuid $locationId, \DateTimeImmutable $since, ?Uuid $exceptRunId, Uuid $companyId): bool;

    /**
     * The movements « Annuler ce mouvement » took back among these, each with the id of the movement that took it back.
     *
     * @param list<Uuid> $movementIds
     *
     * @return array<string, string> the reversal's id by the id of the movement it took back
     */
    public function reversalsOf(array $movementIds, Uuid $companyId): array;

    /** Whether nothing of the movement stands: taken back by a person, or by the undo of its import, not restored since. */
    public function isTakenBack(StockMovement $movement): bool;

    /**
     * The reference of the product this one was merged into, read as the database holds it: asked once the product's stock
     * is held, a merge holding it while it carries the goods away. None while the product stands.
     */
    public function keptInsteadOf(Product $product): ?string;

    /**
     * Holds the stock of a product at a location until the current transaction ends, so a count that reads it and a
     * delivery that takes from it run one after the other; a count would otherwise record its difference from a stock
     * the delivery had already changed. Taken inside a transaction only; callers taking several take them in a fixed order.
     */
    public function lockStockOf(Uuid $productId, Uuid $locationId): void;

    /**
     * The stock of a product at a location, "0.000" when nothing ever moved there; of one of its lots when one is named.
     *
     * @return numeric-string
     */
    public function onHand(Uuid $productId, Uuid $locationId, ?Uuid $lotId = null): string;

    /**
     * The stock of a product that can be sold in one establishment: every location but those in quarantine, whose goods
     * wait for a decision, unless the company counts them (stock.quarantine_on_hand). "0.000" when nothing ever moved there.
     *
     * @return numeric-string
     */
    public function sellableInEstablishment(Uuid $productId, Uuid $establishmentId, bool $quarantineCounted): string;

    /**
     * The stock of a lot wherever it is in its company: how a serial number is known to be in stock once.
     *
     * @return numeric-string
     */
    public function onHandOfLot(Uuid $lotId): string;

    /** @return list<LotOnHand> each lot of the product something moved at the location, with its stock there */
    public function lotsAt(Uuid $productId, Uuid $locationId): array;

    /**
     * What is on hand of each of the products, every location and lot together; a product nothing moved for is "0.000".
     * Named, an establishment narrows it to the locations of that establishment.
     *
     * @param list<Uuid> $productIds
     *
     * @return array<string, numeric-string> by the product's id
     */
    public function totalsOf(Uuid $companyId, array $productIds, bool $quarantineCounted, ?Uuid $establishmentId = null): array;

    /**
     * The products each location of the company holds some of, its lots together: what a shelf says it holds. A
     * product whose movements there come to nothing, or to less, is not held.
     *
     * @return array<string, list<string>> product ids by the location's id
     */
    public function productsHeld(Uuid $companyId): array;

    /** @return list<StockLevel> every location and lot one product of the company moved in, by location then lot */
    public function levelsOf(Uuid $companyId, Uuid $productId): array;

    /** Whether one of the product's receipts still waits for the cost its receiver could not give. */
    public function awaitsCost(Uuid $companyId, Uuid $productId): bool;

    /**
     * One page of the same, searched, narrowed and sorted by the database. The page is bounded; the grouping behind
     * it is not — see StockLevelSearch.
     *
     * @return Page<StockLevel>
     */
    public function searchLevels(Uuid $companyId, StockLevelSearch $search, PageRequest $page): Page;

    /**
     * One page of a company's movements, newest first, narrowed to a product or a location.
     *
     * Rows of the table itself, so unlike searchLevels the total is a count and the page is bounded end to end.
     *
     * @return Page<StockMovement>
     */
    public function searchMovements(Uuid $companyId, StockMovementSearch $search, PageRequest $page): Page;

    /**
     * Which of these movements are sales or deliveries that left their place below zero with no count there since, the
     * rows `StockMovementSearch::$withoutStock` keeps: said of each row of a page, read once for the page.
     *
     * @param list<StockMovement> $movements
     *
     * @return list<string> their ids
     */
    public function soldWithoutStockAmong(Uuid $companyId, array $movements): array;

    /** How many movements a location has seen. */
    public function countAt(Uuid $locationId): int;

    /** @return array<string, int> by location id, how many movements each that saw any has */
    public function countsByLocation(Uuid $companyId): array;

    /** How many movements a product has seen at a location: none means its stock there was never opened. */
    public function countOf(Uuid $productId, Uuid $locationId): int;
}
