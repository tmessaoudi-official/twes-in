<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\Watch;

use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Application\StockSettings\StockQuarantineSettings;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\ProductReorderPointRepository;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Inventory\Domain\ValueObject\StockLocationKind;
use App\Settings\Application\ReadSetting;
use BcMath\Number;

/**
 * Tells the people who keep the stock what the movements just saved mean for them (docs/SPEC.md § 7, alerts rather than
 * reports): a count that found a difference, and a product whose stock in an establishment fell to its reorder point.
 * The second is told when the stock FALLS to the point, not while it stays under it, so a product sitting at its point
 * does not raise one alert for every movement after.
 */
final readonly class RaiseStockAlerts
{
    public function __construct(
        private StockMovementRepository $movements,
        private ProductReorderPointRepository $points,
        private TellStockKeepers $tell,
        private ReadSetting $settings,
    ) {
    }

    /** @param list<StockMovement> $saved movements already stored, so the stock read back includes them */
    public function raise(array $saved): void
    {
        foreach ($saved as $movement) {
            $this->countedDifference($movement);
        }
        $this->raiseFalls($saved);
    }

    /**
     * The falls to a reorder point alone, each product and establishment judged once over all the movements: what a
     * file counted is told as one summary, not count by count.
     *
     * @param list<StockMovement> $saved movements already stored
     */
    public function raiseFalls(array $saved): void
    {
        $falls = [];
        foreach ($saved as $movement) {
            // Goods in quarantine cannot be sold, so what falls is what can be: a move between two places that sell nets to
            // nothing inside its establishment, and one into quarantine takes what it puts aside. A company counting them
            // as on hand judges every place alike.
            if (StockLocationKind::Quarantine === $movement->getLocation()->getKind() && !StockQuarantineSettings::counted($this->settings, $movement->getCompany())) {
                continue;
            }
            $key = $movement->getProduct()->getId()->toRfc4122().'|'.$movement->getLocation()->getEstablishment()->getId()->toRfc4122();
            $falls[$key] = [$movement, ($falls[$key][1] ?? new Number('0.000'))->add($movement->getQuantity())];
        }

        foreach ($falls as [$movement, $net]) {
            if (-1 === $net->compare(0)) {
                $this->fellToItsPoint($movement, $net);
            }
        }
    }

    private function countedDifference(StockMovement $movement): void
    {
        if (StockMovement::SOURCE_COUNT !== $movement->getSourceType() || 0 === new Number($movement->getQuantity())->compare(0)) {
            return;
        }
        $product = $movement->getProduct();
        $this->tell->countDifference($movement->getCompany()->getId(), $movement->getRecordedBy(), [
            'product_id' => $product->getId()->toRfc4122(),
            'reference' => $product->getReference(),
            'product' => $product->getDetails()->name,
            'location' => $movement->getLocation()->getCode(),
            'difference' => $movement->getQuantity(),
            'unit' => $product->getUnit()->getName(),
        ]);
    }

    private function fellToItsPoint(StockMovement $movement, Number $net): void
    {
        $product = $movement->getProduct();
        $establishment = $movement->getLocation()->getEstablishment();
        // A point of its own there, else the company's default, which a product whose stock is not kept never falls
        // to: an import undone or a merge still moves one whose keeping was switched off since.
        $reorderAt = $this->points->ofProductInEstablishment($product->getId(), $establishment->getId())?->getQuantity()
            ?? (KeepStock::keptOf($this->settings, $product) ? StockWatchSettings::defaultReorderPoint($this->settings, $movement->getCompany()) : null);
        if (null === $reorderAt || !is_numeric($reorderAt) || !$product->isActive()) {
            return;
        }
        $after = new Number($this->movements->sellableInEstablishment($product->getId(), $establishment->getId(), StockQuarantineSettings::counted($this->settings, $movement->getCompany())));
        $before = $after->sub($net);
        $limit = new Number($reorderAt);
        if (1 === $before->compare($limit) && $after->compare($limit) <= 0) {
            $this->tell->low($movement->getCompany()->getId(), [
                'product_id' => $product->getId()->toRfc4122(),
                'reference' => $product->getReference(),
                'product' => $product->getDetails()->name,
                'establishment' => $establishment->getName(),
                'on_hand' => $after->value,
                'point' => $reorderAt,
                'unit' => $product->getUnit()->getName(),
            ]);
        }
    }
}
