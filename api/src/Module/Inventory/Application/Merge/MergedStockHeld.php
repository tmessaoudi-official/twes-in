<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\Merge;

use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Inventory\Domain\ValueObject\RunningValue;
use App\Module\Products\Domain\Repository\ProductRepository;
use BcMath\Number;
use Symfony\Component\Uid\Uuid;

/**
 * What a merge would carry of each product's stock, said before it runs and read only: no lock, no lot, no movement.
 * Each product is said as itself, whichever is kept, since the person picks the one kept after reading it: the goods it
 * holds, the places holding them and their worth, as `CarryMergedStock` would carry them away; or why the merge will
 * be refused whichever is kept, a receipt waiting for its cost, or goods held by a product merged by whoever reads no
 * costs. What depends on the product kept (a serial number or a lot date it already holds) is said once the merge runs.
 */
final readonly class MergedStockHeld
{
    /** A product holding goods, carried to the product kept when merged away. */
    public const string STOCK = 'stock';
    /** A product holding goods, merged away only by whoever reads costs: they move what the product kept is worth. */
    public const string STOCK_UNSEEN = 'stock_unseen';
    /** One of the product's receipts waits for its cost, which refuses the merge whichever product is kept. */
    public const string COST_PENDING = 'cost_pending';

    public function __construct(private StockMovementRepository $movements, private ProductRepository $products)
    {
    }

    /**
     * @param non-empty-list<Uuid> $productIds
     * @param bool                 $readsStock whether the person may read how much is held and where
     * @param bool                 $readsCosts whether the person may read what it is worth, and so carry it
     *
     * @return array<string, list<array{kind: string, params: array<string, string|int>}>> by product id, one holding nothing left out
     */
    public function said(Uuid $companyId, array $productIds, bool $readsStock, bool $readsCosts): array
    {
        $said = [];
        foreach ($productIds as $productId) {
            $key = $productId->toRfc4122();
            if ($this->movements->awaitsCost($companyId, $productId)) {
                $said[$key] = [['kind' => self::COST_PENDING, 'params' => []]];
                continue;
            }
            $quantity = new Number('0.000');
            $places = [];
            $held = [];
            foreach ($this->movements->levelsOf($companyId, $productId) as $level) {
                $each = is_numeric($level->quantity) ? $level->quantity : throw new \LogicException('A level\'s quantity is a number.');
                // A level of nothing carries nothing; a shortage is carried as goods are, so it is held too.
                if (0 === new Number($each)->compare(0)) {
                    continue;
                }
                $held[] = $each;
                $quantity = $quantity->add($each);
                $places[$level->locationId->toRfc4122()] = true;
            }
            if ([] === $held) {
                continue;
            }
            $figures = $readsStock ? ['quantity' => $quantity->value, 'places' => \count($places)] : [];
            if (!$readsCosts) {
                $said[$key] = [['kind' => self::STOCK_UNSEEN, 'params' => $figures]];
                continue;
            }
            $value = $readsStock ? $this->worth($companyId, $productId, $held) : null;
            $said[$key] = [['kind' => self::STOCK, 'params' => null === $value ? $figures : [...$figures, 'value' => $value]]];
        }

        return $said;
    }

    /**
     * What the goods leave the product worth, level after level as the merge's movements take them: each at the average
     * it finds, as the store values a movement that comes with no cost. Null when nothing gives them a cost.
     *
     * @param non-empty-list<numeric-string> $held
     *
     * @return numeric-string|null four decimals
     */
    private function worth(Uuid $companyId, Uuid $productId, array $held): ?string
    {
        $product = $this->products->ofIdInCompany($productId, $companyId) ?? throw new \LogicException('A product holding goods is there.');
        $running = RunningValue::of($this->movements->valuedTotalsOf($product));
        $worth = new Number('0.0000000');
        foreach ($held as $quantity) {
            $cost = $running->average($product->getDetails()->costPrice);
            if (null === $cost) {
                return null;
            }
            $worth = $worth->add(new Number($quantity)->mul($cost));
            $running = $running->after(new Number('0')->sub($quantity)->value, $cost);
        }

        return $worth->round(4)->value;
    }
}
