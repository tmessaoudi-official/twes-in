<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\ReceiptCost;

use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Application\StockMovementNotFound;
use App\Module\Inventory\Domain\Exception\InvalidStockMovement;
use App\Module\Inventory\Domain\Exception\StockMovementCostKnown;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Inventory\Domain\ValueObject\CostBasis;
use App\Shared\Application\Transactions;
use App\Tenancy\Application\Closing\OpenBooks;
use App\Tenancy\Domain\Exception\PeriodClosed;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * « Corriger le coût »: the unit cost a receipt was given wrong, put right by whoever reads costs, whatever left the
 * stock since. The share that went with the goods gone is booked to the cost of sales, what is left is worth the right
 * cost, and the cost it replaces stays with who typed it.
 */
final readonly class CorrectReceiptCost
{
    public function __construct(private StockMovementRepository $movements, private KeepStock $stock, private OpenBooks $books, private Transactions $transactions)
    {
    }

    /**
     * @param string|null $replaces the cost whoever corrects it was shown, none for a receipt with none
     *
     * @throws StockMovementNotFound  for a movement that is no receipt of the company
     * @throws StockMovementCostKnown also when the books are closed on the day it came in: they were closed on that worth
     * @throws InvalidStockMovement
     */
    public function handle(Company $company, Uuid $movementId, string $unitCost, ?string $replaces, ?CostBasis $apply, ?Uuid $actorUserId): StockMovement
    {
        return $this->transactions->run(function () use ($company, $movementId, $unitCost, $replaces, $apply, $actorUserId): StockMovement {
            $receipt = $this->movements->ofIdInCompany($movementId, $company->getId());
            if (null === $receipt || StockMovement::SOURCE_RECEIPT !== $receipt->getSourceType()) {
                throw new StockMovementNotFound();
            }
            $this->stock->holdReceipt($receipt);
            try {
                $this->books->admit($company, $receipt->getAt()->setTimezone(new \DateTimeZone($company->getTimezone())));
            } catch (PeriodClosed $closed) {
                // Said in its own words, the closing left unchained: it is answered as a day to choose again, and no day is
                // being chosen here.
                throw new StockMovementCostKnown($closed->getMessage(), 'receipt_period_closed');
            }
            // Two people correcting it at once: the second typed theirs against a cost that is no longer there.
            if (!$receipt->isCostToComplete() && $replaces !== $receipt->getUnitCost()) {
                throw new StockMovementCostKnown('The cost was put right meanwhile.', 'receipt_cost_changed');
            }

            return $this->stock->putCostRight($company, $receipt, $unitCost, $apply, $actorUserId);
        });
    }
}
