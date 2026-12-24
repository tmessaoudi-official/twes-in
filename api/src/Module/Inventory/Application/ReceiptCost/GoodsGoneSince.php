<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application\ReceiptCost;

use App\Module\Inventory\Application\IssuedInvoices;
use App\Module\Inventory\Application\SourceDeliveryNotes;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Inventory\Domain\ValueObject\LaterMovement;
use App\Module\Inventory\Domain\ValueObject\StockMovementKind;
use BcMath\Number;
use Symfony\Component\Uid\Uuid;

/**
 * What happened to a product's stock after a receipt, as the split of its late cost reads it (`LateCost`): goods moved
 * from one place to another went nowhere, and goods that came back (a movement or an import taken back, a delivery note
 * cancelled, a sale credited) were not sold, so each such movement names those it takes back.
 */
final readonly class GoodsGoneSince
{
    public function __construct(private StockMovementRepository $movements, private IssuedInvoices $invoices, private SourceDeliveryNotes $notes)
    {
    }

    /** @return list<LaterMovement> the valued movements after it, in the order they were valued */
    public function receipt(StockMovement $receipt): array
    {
        $since = array_values(array_filter(
            $this->movements->valuedAfter($receipt),
            static fn (StockMovement $later): bool => StockMovement::SOURCE_MOVE !== $later->getSourceType() && StockMovement::SOURCE_MOVE !== $later->getReverses()?->getSourceType(),
        ));
        $places = [];
        foreach ($since as $index => $later) {
            $places[$later->getId()->toRfc4122()] = $index;
        }
        $undone = self::importsUndone($since);

        return array_map(function (StockMovement $later) use ($places, $undone): LaterMovement {
            $id = $later->getId()->toRfc4122();
            $taken = match (true) {
                null !== $later->getReverses() => [$later->getReverses()],
                \array_key_exists($id, $undone) => null === $undone[$id] ? [] : [$undone[$id]],
                StockMovement::SOURCE_DELIVERY_NOTE === $later->getSourceType() && StockMovementKind::In === $later->getKind() => $this->takenOutBy($later, [[StockMovement::SOURCE_DELIVERY_NOTE, $later->getSourceId()]]),
                StockMovement::SOURCE_CREDIT_NOTE === $later->getSourceType() => $this->takenOutBy($later, $this->salesCorrectedBy($later)),
                default => null,
            };
            if (null === $taken) {
                return LaterMovement::ofItsOwn($later->getQuantity());
            }
            $of = new Number('0.000');
            $indexes = [];
            foreach ($taken as $movement) {
                $quantity = new Number($movement->getQuantity());
                $of = $of->add(-1 === $quantity->compare(0) ? $quantity->mul(-1) : $quantity);
                $index = $places[$movement->getId()->toRfc4122()] ?? null;
                if (null !== $index) {
                    $indexes[] = $index;
                }
            }

            return LaterMovement::takingBack($later->getQuantity(), $indexes, $of->value);
        }, $since);
    }

    /**
     * The movement each import's undo or restore takes back, by the taking one's id; null when it was made before. A
     * restore keeps the source of the undo it answers; an undo names no movement, and is the opposite of the one it takes
     * back: the same goods at the same place and lot, at the same cost.
     *
     * @param list<StockMovement> $since
     *
     * @return array<string, StockMovement|null>
     */
    private static function importsUndone(array $since): array
    {
        $taken = [];
        $standing = [];
        foreach ($since as $later) {
            $id = $later->getId()->toRfc4122();
            if (null !== $later->getImportRunId()) {
                $standing[$id] = $later;
            } elseif (StockMovement::SOURCE_IMPORT_UNDO === $later->getSourceType()) {
                $imported = array_find($standing, static fn (StockMovement $each): bool => self::opposite($each, $later));
                $taken[$id] = $imported;
                if (null !== $imported) {
                    unset($standing[$imported->getId()->toRfc4122()]);
                }
            } elseif (StockMovement::SOURCE_IMPORT_REDO === $later->getSourceType()) {
                $undo = array_find($since, static fn (StockMovement $each): bool => StockMovement::SOURCE_IMPORT_UNDO === $each->getSourceType() && true === $each->getSourceId()?->equals($later->getSourceId()));
                $taken[$id] = $undo;
                $imported = null === $undo ? null : ($taken[$undo->getId()->toRfc4122()] ?? null);
                if (null !== $imported) {
                    $standing[$imported->getId()->toRfc4122()] = $imported;
                }
            }
        }

        return $taken;
    }

    private static function opposite(StockMovement $movement, StockMovement $taking): bool
    {
        return $movement->getLocation() === $taking->getLocation()
            && $movement->getLot() === $taking->getLot()
            && $movement->getUnitCost() === $taking->getUnitCost()
            && 0 === new Number($movement->getQuantity())->add($taking->getQuantity())->compare(0);
    }

    /**
     * What the documents took out of the product, place and lot the goods came back to; null when none did.
     *
     * @param list<array{string, Uuid|null}> $sources
     *
     * @return non-empty-list<StockMovement>|null
     */
    private function takenOutBy(StockMovement $back, array $sources): ?array
    {
        $out = [];
        foreach ($sources as [$type, $id]) {
            foreach (null === $id ? [] : $this->movements->ofSource($type, $id, $back->getCompany()->getId()) as $movement) {
                if (StockMovementKind::Out === $movement->getKind()
                    && $movement->getProduct()->standingFor() === $back->getProduct()->standingFor()
                    && $movement->getLocation() === $back->getLocation()
                    && 0 === strcasecmp((string) $movement->getLot()?->getCode(), (string) $back->getLot()?->getCode())) {
                    $out[] = $movement;
                }
            }
        }

        return [] === $out ? null : $out;
    }

    /**
     * What sold the goods a credit note brought back, as bringing them back counts it (MoveStockOnInvoices): the invoice it
     * corrects, the others of its goods, one of which took out what it found out already, and the delivery notes they
     * were all built from.
     *
     * @return list<array{string, Uuid|null}>
     */
    private function salesCorrectedBy(StockMovement $back): array
    {
        $companyId = $back->getCompany()->getId();
        $credit = null === $back->getSourceId() ? null : $this->invoices->issued($companyId, $back->getSourceId());
        $corrected = $back->getReversesSourceId();
        $sources = [[StockMovement::SOURCE_INVOICE, $corrected]];
        $delivered = $credit->correctedSourceLineIds ?? [];
        foreach (null === $corrected ? [] : $this->invoices->sharingGoods($companyId, $corrected) as $other) {
            $sources[] = [StockMovement::SOURCE_INVOICE, $other->invoiceId];
            $delivered = [...$delivered, ...$other->sourceDeliveryNoteLineIds];
        }
        foreach ([] === $delivered ? [] : $this->notes->ofLines($delivered, $companyId) as $noteId) {
            $sources[] = [StockMovement::SOURCE_DELIVERY_NOTE, $noteId];
        }

        return $sources;
    }
}
