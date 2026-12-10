<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Module\DeliveryNotes\Domain\ValueObject\DeliveredQuantity;
use App\Module\Inventory\Application\MoveStockForDeliveryNotes;
use App\Module\Products\Domain\Model\Product;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tests\Concurrency\Support\Outcome;
use App\Tests\Concurrency\Support\Race;
use App\Tests\Concurrency\Support\SaleRaceTestCase;
use App\Tests\Concurrency\Support\Steps\MoveSaleStockAndLinger;
use Symfony\Component\Uid\Uuid;

/**
 * One invoice's stock moved twice at once, as a redelivered message or the replay command beside the worker moves it:
 * the goods leave once and the run behind ends quietly. Asked only before the move's transaction, « has this document
 * moved? » answers no to both; the movements' unique key then refuses the second write, a failure the listener records
 * and tells the stock keepers as a move that never happened.
 */
final class StockMoveRaceTest extends SaleRaceTestCase
{
    protected function saleWithoutStock(): string
    {
        return 'allow';
    }

    protected function onHand(): string
    {
        return '5';
    }

    public function testOneInvoicesStockMovedTwiceAtOnceLeavesOnce(): void
    {
        $outcomes = Race::run(MoveSaleStockAndLinger::class, 2, [
            'company' => $this->company->getId()->toRfc4122(),
            'product' => $this->productId,
            'establishment' => $this->establishment(),
            'source' => Uuid::v7()->toRfc4122(),
            'lingerMs' => 1500,
        ]);

        foreach ($outcomes as $outcome) {
            self::assertSame(Outcome::OK, $outcome->kind, $outcome->describe());
        }
        self::assertSame(['4.000'], array_column($this->levels(), 'quantity'), 'one unit left once, however many times its move ran');
    }

    /** The same for a credit note's return: what it gives back comes back once. */
    public function testOneCreditNotesReturnMovedTwiceAtOnceComesBackOnce(): void
    {
        $establishment = $this->establishment();
        $product = $this->em()->find(Product::class, Uuid::fromString($this->productId));
        self::assertNotNull($product);
        $invoice = Uuid::v7();
        $sold = [new DeliveredQuantity($product->getId(), '2', $product->getUnit()->getId())];
        static::getContainer()->get(MoveStockForDeliveryNotes::class)->invoiced($invoice, $this->company->getId(), Uuid::fromString($establishment), $sold);
        self::assertSame(['3.000'], array_column($this->levels(), 'quantity'), 'the sale moved before the race');

        $outcomes = Race::run(MoveSaleStockAndLinger::class, 2, [
            'company' => $this->company->getId()->toRfc4122(),
            'product' => $this->productId,
            'establishment' => $establishment,
            'source' => Uuid::v7()->toRfc4122(),
            'move' => 'return',
            'invoice' => $invoice->toRfc4122(),
            'lingerMs' => 1500,
        ]);

        foreach ($outcomes as $outcome) {
            self::assertSame(Outcome::OK, $outcome->kind, $outcome->describe());
        }
        self::assertSame(['4.000'], array_column($this->levels(), 'quantity'), 'one unit back once, however many times its return ran');
    }

    /** The same for a delivery note cancelled: what it took comes back once. */
    public function testOneCancelledDeliveryNotesGoodsBroughtBackTwiceAtOnceComeBackOnce(): void
    {
        $establishment = $this->establishment();
        $product = $this->em()->find(Product::class, Uuid::fromString($this->productId));
        self::assertNotNull($product);
        $note = Uuid::v7();
        $taken = [new DeliveredQuantity($product->getId(), '2', $product->getUnit()->getId())];
        static::getContainer()->get(MoveStockForDeliveryNotes::class)->validated($note, $this->company->getId(), Uuid::fromString($establishment), $taken);
        self::assertSame(['3.000'], array_column($this->levels(), 'quantity'), 'the note moved before the race');

        $outcomes = Race::run(MoveSaleStockAndLinger::class, 2, [
            'company' => $this->company->getId()->toRfc4122(),
            'product' => $this->productId,
            'establishment' => $establishment,
            'source' => $note->toRfc4122(),
            'move' => 'cancel',
            'lingerMs' => 1500,
        ]);

        foreach ($outcomes as $outcome) {
            self::assertSame(Outcome::OK, $outcome->kind, $outcome->describe());
        }
        self::assertSame(['5.000'], array_column($this->levels(), 'quantity'), 'what it took back once, however many times its cancellation ran');
    }

    private function establishment(): string
    {
        $establishments = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId());
        self::assertNotSame([], $establishments);

        return $establishments[0]->getId()->toRfc4122();
    }
}
