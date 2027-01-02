<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\ReceiptCost;

use App\Module\Inventory\Application\StockMovementNotFound;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Shared\Application\Accounts\AccountNames;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/** The cost of a receipt as it is now, and each cost that was put right, the latest first, with who typed it. */
final readonly class ReadReceiptCostHistory
{
    public function __construct(private StockMovementRepository $movements, private AccountNames $names)
    {
    }

    /** @throws StockMovementNotFound for a movement that is no receipt of the company */
    public function read(Company $company, Uuid $movementId): ReceiptCostHistory
    {
        $receipt = $this->movements->ofIdInCompany($movementId, $company->getId());
        if (null === $receipt || StockMovement::SOURCE_RECEIPT !== $receipt->getSourceType()) {
            throw new StockMovementNotFound();
        }
        $corrections = array_values(array_filter(
            $this->movements->ofSource(StockMovement::SOURCE_COST_CORRECTION, $receipt->getId(), $company->getId()),
            static fn (StockMovement $each): bool => $each->putsCostRight(),
        ));
        usort($corrections, static fn (StockMovement $a, StockMovement $b): int => $b->getSourcePart() <=> $a->getSourcePart());
        $people = [$receipt->getCostTypedBy()];
        foreach ($corrections as $each) {
            array_push($people, $each->getReplacedCostTypedBy(), $each->getRecordedBy());
        }
        $names = $this->names->namesOf(array_values(array_filter($people, static fn (?Uuid $id): bool => null !== $id)));
        $name = static fn (?Uuid $id): ?string => null === $id ? null : $names[$id->toRfc4122()] ?? null;

        return new ReceiptCostHistory(
            $receipt->getUnitCost(),
            $receipt->isCostTyped(),
            $name($receipt->getCostTypedBy()),
            \array_map(static fn (StockMovement $each): ReplacedCost => new ReplacedCost($each->getCostReplaced(), $name($each->getReplacedCostTypedBy()), $name($each->getRecordedBy()), $each->getAt()), $corrections),
        );
    }
}
