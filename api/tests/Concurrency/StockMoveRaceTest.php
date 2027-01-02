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
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Records\Application\Merge\MergeTransacted;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tests\Concurrency\Support\Outcome;
use App\Tests\Concurrency\Support\Race;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\SaleRaceTestCase;
use App\Tests\Concurrency\Support\Signal;
use App\Tests\Concurrency\Support\Steps\CarryMergedStockWhileReceiving;
use App\Tests\Concurrency\Support\Steps\MergeWhileIssuing;
use App\Tests\Concurrency\Support\Steps\MoveSaleStockAndLinger;
use App\Tests\Concurrency\Support\Steps\ReceiveInOppositeOrders;
use App\Tests\Support\MakesMovedDocuments;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * One invoice's stock moved twice at once, as a redelivered message or the replay command beside the worker moves it:
 * the goods leave once and the run behind ends quietly. Asked only before the move's transaction, « has this document
 * moved? » answers no to both; the movements' unique key then refuses the second write, a failure the listener records
 * and tells the stock keepers as a move that never happened.
 */
final class StockMoveRaceTest extends SaleRaceTestCase
{
    use MakesMovedDocuments;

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
        $invoice = $this->savedInvoice();

        $outcomes = Race::run(MoveSaleStockAndLinger::class, 2, [
            'company' => $this->company->getId()->toRfc4122(),
            'product' => $this->productId,
            'establishment' => $this->establishment(),
            'source' => $invoice->toRfc4122(),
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
        $invoice = $this->savedInvoice();
        $creditNote = $this->savedInvoice();
        $sold = [new DeliveredQuantity($product->getId(), '2', $product->getUnit()->getId())];
        static::getContainer()->get(MoveStockForDeliveryNotes::class)->invoiced($invoice, $this->company->getId(), Uuid::fromString($establishment), $sold);
        self::assertSame(['3.000'], array_column($this->levels(), 'quantity'), 'the sale moved before the race');

        $outcomes = Race::run(MoveSaleStockAndLinger::class, 2, [
            'company' => $this->company->getId()->toRfc4122(),
            'product' => $this->productId,
            'establishment' => $establishment,
            'source' => $creditNote->toRfc4122(),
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
        $note = $this->aDeliveryNoteAt($this->anEstablishment());
        $this->saved();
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

    /**
     * Two deliveries of the same goods, their lines the other way round, received at once: one waits for the other. Each
     * taking its goods in its own order, PostgreSQL ended one of them, and whoever received it had to start again.
     */
    public function testTwoDeliveriesNamingTheSameGoodsInOppositeOrdersAreBothReceived(): void
    {
        $ids = [$this->productId, $this->product('ART-002')];
        sort($ids);

        $outcomes = Race::run(ReceiveInOppositeOrders::class, 2, ['company' => $this->company->getId()->toRfc4122(), 'low' => $ids[0], 'high' => $ids[1], 'place' => $this->place(), 'signal' => Signal::draw()]);

        foreach ($outcomes as $outcome) {
            self::assertSame(Outcome::OK, $outcome->kind, $outcome->describe());
            self::assertSame(2, $outcome->value, 'both lines received');
        }
        self::assertSame(['11.000'], array_column($this->levels(), 'quantity'), 'five there, three from each delivery');
    }

    /** The same for goods merged while a delivery names some of them: the merge holds every one of them in the same order. */
    public function testGoodsMergedWhileADeliveryOfThemIsReceivedAreAllCarried(): void
    {
        // Three of their own: the goods the race starts from were received by a seller who reads no cost, which holds a merge.
        $ids = [$this->product('ART-002'), $this->product('ART-003'), $this->product('ART-004')];
        sort($ids);

        $outcomes = Race::run(CarryMergedStockWhileReceiving::class, 2, [
            'company' => $this->company->getId()->toRfc4122(), 'low' => $ids[0], 'middle' => $ids[1], 'high' => $ids[2], 'place' => $this->place(), 'actor' => $this->sellerId, 'signal' => Signal::draw(),
        ]);

        self::assertSame([Outcome::OK, Outcome::OK], \array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), implode("\n", \array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes)));
        $held = $this->em()->getConnection()->fetchAllKeyValue('SELECT product_id, sum(quantity) FROM stock_movement WHERE company_id = ? AND product_id <> ? GROUP BY product_id HAVING sum(quantity) <> 0', [$this->company->getId()->toRfc4122(), $this->productId]);
        self::assertSame([$ids[2] => '6.000'], $held, 'the three received of each, all on the product kept');
    }

    /** And for a merge undone while more of the product kept comes in: the undo waits, then is refused, as the product kept has traded. */
    public function testAMergeUndoneWhileMoreOfTheProductKeptIsReceivedWaitsForIt(): void
    {
        $ids = [$this->product('ART-002'), $this->product('ART-003'), $this->product('ART-004')];
        sort($ids);
        [$low, $middle, $high] = \array_map(Uuid::fromString(...), $ids);
        $container = static::getContainer();
        self::assertInstanceOf(TestContainer::class, $container);
        $actor = Uuid::fromString($this->sellerId);
        RacerContext::provedAgain($container, $actor);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $merge = CarryMergedStockWhileReceiving::merge($container, $company, $high, [$low, $middle], $actor);

        $outcomes = Race::run(CarryMergedStockWhileReceiving::class, 2, [
            'company' => $this->company->getId()->toRfc4122(), 'low' => $ids[0], 'middle' => $ids[1], 'high' => $ids[2], 'place' => $this->place(), 'actor' => $this->sellerId, 'signal' => Signal::draw(), 'undoing' => $merge->toRfc4122(),
        ]);

        $described = implode("\n", \array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        self::assertSame([Outcome::OK, Outcome::ERROR], \array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), $described);
        self::assertStringContainsString(MergeTransacted::class, $outcomes[1]->message, 'refused for the receipt it waited for');
    }

    /**
     * An issue holds its invoice, then the stock of what it sells; so does a merge of that product, which moves its drafts:
     * taking the stock first, each held what the other waited for and PostgreSQL ended one of them.
     */
    public function testAProductMergedWhileADraftOfItIsIssuedWaitsForTheIssue(): void
    {
        [$kept, $merged, $invoice] = $this->aDraftSellingOneOfTwo();

        $outcomes = Race::run(MergeWhileIssuing::class, 2, ['company' => $this->company->getId()->toRfc4122(), 'invoice' => $invoice, 'kept' => $kept, 'merged' => $merged, 'actor' => $this->sellerId, 'signal' => Signal::draw()]);

        $described = implode("\n", \array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        self::assertSame([Outcome::OK, Outcome::OK], \array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), $described);
        self::assertSame(['issued', $merged], $this->em()->getConnection()->fetchNumeric('SELECT i.status, l.product_id::text FROM invoice i JOIN invoice_line l ON l.invoice_id = i.id WHERE i.id = ?', [$invoice]), 'what was issued names the product it printed');
    }

    /** The same for a merge undone while the draft it moved is issued: the undo waits, then is refused, as the product kept has traded. */
    public function testAMergeUndoneWhileTheDraftItMovedIsIssuedWaitsForTheIssue(): void
    {
        [$kept, $merged, $invoice] = $this->aDraftSellingOneOfTwo();
        $container = static::getContainer();
        self::assertInstanceOf(TestContainer::class, $container);
        $actor = Uuid::fromString($this->sellerId);
        RacerContext::provedAgain($container, $actor);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $merge = CarryMergedStockWhileReceiving::merge($container, $company, Uuid::fromString($kept), [Uuid::fromString($merged)], $actor);

        $outcomes = Race::run(MergeWhileIssuing::class, 2, ['company' => $this->company->getId()->toRfc4122(), 'invoice' => $invoice, 'actor' => $this->sellerId, 'signal' => Signal::draw(), 'undoing' => $merge->toRfc4122()]);

        $described = implode("\n", \array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        self::assertSame([Outcome::OK, Outcome::ERROR], \array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes), $described);
        self::assertStringContainsString(MergeTransacted::class, $outcomes[1]->message, 'refused for the invoice it waited for');
        self::assertSame(['issued', $kept], $this->em()->getConnection()->fetchNumeric('SELECT i.status, l.product_id::text FROM invoice i JOIN invoice_line l ON l.invoice_id = i.id WHERE i.id = ?', [$invoice]), 'what was issued names the product it printed');
    }

    /** @return array{string, string, string} the product to keep, the one to merge into it, and a draft invoice selling the latter */
    private function aDraftSellingOneOfTwo(): array
    {
        [$kept, $merged] = [$this->product('ART-002'), $this->product('ART-003')];
        $this->productId = $merged;

        return [$kept, $merged, $this->draft('invoices', $this->customer())];
    }

    private function product(string $reference): string
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        $first = $this->em()->find(Product::class, Uuid::fromString($this->productId));
        self::assertNotNull($company);
        self::assertNotNull($first);
        $product = Product::create($company, $reference, new ProductDetails('Ponceuse', null, ProductKind::Goods, '180'), $first->getUnit(), null, [], self::heldNow());
        $this->em()->persist($product);
        $this->saved();

        return $product->getId()->toRfc4122();
    }

    private function place(): string
    {
        $this->getJson($this->path('stock-locations'));
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->jsonList()[0], 'id');
    }

    private function establishment(): string
    {
        return $this->anEstablishment()->getId()->toRfc4122();
    }

    private function anEstablishment(): Establishment
    {
        $establishments = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId());
        self::assertNotSame([], $establishments);

        return $establishments[0];
    }

    /** The document whose goods the racers move, saved where each of them reads it. */
    private function savedInvoice(): Uuid
    {
        $invoice = $this->anInvoiceAt($this->anEstablishment());
        $this->saved();

        return $invoice;
    }
}
