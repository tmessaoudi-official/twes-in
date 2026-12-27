<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\ReceiptCost;

use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Inventory\Domain\Service\LateCost;
use App\Module\Inventory\Domain\ValueObject\RunningValue;
use App\Module\Inventory\Domain\ValueObject\StockMovementKind;
use BcMath\Number;

/**
 * Goods received by mistake and taken back after a sale: the sale left at an average the mistake had moved, so the
 * receipt leaving at its own cost alone would leave the stock worth too little, below nothing at worst, or too much. The
 * share the sales took of it goes back with it, against the cost of sales, as a late cost's is split (docs/SPEC.md § 7,
 * the B-F4 ruling), whoever takes it back: « Annuler ce mouvement » or « Annuler cet import ».
 */
final readonly class CostsGivenBack
{
    public function __construct(private StockMovementRepository $movements, private GoodsGoneSince $goneSince)
    {
    }

    /**
     * What to book beside the movement that takes this one back, read before that one is saved; null when no goods had
     * gone since, or when it brought none in.
     *
     * @return numeric-string|null
     */
    public function share(StockMovement $receipt): ?string
    {
        if (1 !== new Number($receipt->getQuantity())->compare(0) || null === $receipt->getUnitCost()) {
            return null;
        }
        $this->movements->lockValueOf($receipt->getProduct()->getId());
        if (!$this->goodsGoneAfter($receipt)) {
            return null;
        }

        return LateCost::takenBackShare(
            $receipt->value(),
            $receipt->getQuantity(),
            RunningValue::of($this->movements->valuedTotalsBefore($receipt)),
            RunningValue::of($this->movements->valuedTotalsOf($receipt->getProduct())),
            $this->goneSince->receipt($receipt),
        );
    }

    /** Whether goods of its product left after it, one place's to another's aside. */
    public function goodsGoneAfter(StockMovement $movement): bool
    {
        return array_any(
            $this->movements->valuedAfter($movement),
            static fn (StockMovement $later): bool => StockMovementKind::In !== $later->getKind() && -1 === new Number($later->getQuantity())->compare(0) && StockMovement::SOURCE_MOVE !== $later->getSourceType(),
        );
    }
}
