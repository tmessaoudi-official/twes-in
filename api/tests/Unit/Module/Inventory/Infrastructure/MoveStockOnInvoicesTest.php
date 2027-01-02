<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Inventory\Infrastructure;

use App\Fiscal\Domain\Model\Unit;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Module\Inventory\Application\IssuedInvoices;
use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Application\Location\ManageStockLocations;
use App\Module\Inventory\Application\MoveStockForDeliveryNotes;
use App\Module\Inventory\Application\ReceiptCost\GoodsGoneSince;
use App\Module\Inventory\Application\Replay\StockMoveFailures;
use App\Module\Inventory\Application\SourceDeliveryNotes;
use App\Module\Inventory\Application\Watch\TellStockKeepers;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Inventory\Domain\Model\StockLot;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\ValueObject\FailedMove;
use App\Module\Inventory\Domain\ValueObject\StockMovementKind;
use App\Module\Inventory\Infrastructure\Invoices\MoveStockOnInvoices;
use App\Module\Inventory\Infrastructure\Module\InventoryModule;
use App\Module\Invoices\Domain\Event\InvoiceIssued;
use App\Module\Invoices\Domain\ValueObject\InvoicedQuantity;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Module\Products\Infrastructure\Module\ProductsModule;
use App\ModuleRegistry\Application\ModuleCatalog;
use App\ModuleRegistry\Application\ModuleStates;
use App\Settings\Application\BusinessDefaultSettings;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingCatalog;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemoryCompanies;
use App\Tests\Support\InMemoryEffects;
use App\Tests\Support\InMemoryEstablishments;
use App\Tests\Support\InMemoryMemberships;
use App\Tests\Support\InMemoryModuleStates;
use App\Tests\Support\InMemoryNotifications;
use App\Tests\Support\InMemoryProductHomeLocations;
use App\Tests\Support\InMemoryProducts;
use App\Tests\Support\InMemoryRecordVersions;
use App\Tests\Support\InMemorySettings;
use App\Tests\Support\InMemoryStockLocations;
use App\Tests\Support\InMemoryStockLots;
use App\Tests\Support\InMemoryStockMoveFailures;
use App\Tests\Support\InMemoryStockMovements;
use App\Tests\Support\NoIssuedInvoices;
use App\Tests\Support\NoSourceDeliveryNotes;
use App\Tests\Support\RecordingLiveChanges;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class MoveStockOnInvoicesTest extends TestCase
{
    private InMemoryNotifications $notifications;
    private InMemoryEffects $effects;
    private InMemoryStockMoveFailures $failures;
    private InMemoryStockMovements $movements;
    private Company $company;
    private Establishment $establishment;
    private Product $laptop;
    private Product $fitting;
    private Product $oldLaptop;
    private Unit $piece;
    /** @var list<InvoiceIssued> the credit notes the invoices' port answers for any invoice */
    private array $creditNotes = [];

    public function testAnInvoiceTakesWhatItSoldOutOfTheEstablishmentsStockOnceNamingItself(): void
    {
        $invoiceId = Uuid::v7();
        [$listener] = $this->listener(new FakeTransactions());
        $issued = $this->issued([new InvoicedQuantity($this->laptop->getId(), '2.000', $this->piece->getId())], $invoiceId);

        $listener($issued);
        $listener($issued);

        self::assertCount(1, $this->movements->movements, 'an event handled twice moves nothing the second time');
        $movement = $this->movements->movements[0];
        self::assertSame([StockMovementKind::Out, '-2.000', StockMovement::SOURCE_INVOICE], [$movement->getKind(), $movement->getQuantity(), $movement->getSourceType()]);
        self::assertTrue($invoiceId->equals($movement->getSourceId()));
    }

    public function testAServiceAndAnInvoiceWithNothingDrawnByHandMoveNoStockAndAreNotSaid(): void
    {
        [$listener, $logger] = $this->listener(new FakeTransactions());

        $listener($this->issued([new InvoicedQuantity($this->fitting->getId(), '1.000', $this->piece->getId())]));
        $listener($this->issued([]));

        self::assertSame([[], []], [$this->movements->movements, $logger->logged]);
        self::assertSame([], $this->notifications->published);
        self::assertSame([], $this->effects->said);
    }

    public function testACreditNoteTakesNothingOutWhateverItsEventCarries(): void
    {
        [$listener] = $this->listener(new FakeTransactions());

        $listener($this->issued([new InvoicedQuantity($this->laptop->getId(), '1.000', $this->piece->getId())], type: InvoiceType::CreditNote));

        self::assertSame([], $this->movements->movements);
    }

    public function testASaleThatMovedNoStockIsLoggedAndItsStockKeepersToldAndNothingIsThrown(): void
    {
        $failing = new class implements Transactions {
            public function run(callable $work): mixed
            {
                throw new \RuntimeException('connection lost');
            }

            public function active(): bool
            {
                return false;
            }
        };
        [$listener, $logger] = $this->listener($failing);

        $listener($this->issued([new InvoicedQuantity($this->laptop->getId(), '1.000', $this->piece->getId())]));

        self::assertSame([], $this->movements->movements);
        self::assertSame('error', $logger->logged[0][0]);
        self::assertStringContainsString('FAC-2026-00001', $logger->logged[0][1]);
        self::assertSame([TellStockKeepers::INVOICE_MOVED_NO_STOCK], \array_map(static fn ($n) => $n->type, $this->notifications->published));
        self::assertSame([['stock.document_not_moved', $this->effects->said[0]->id?->toRfc4122(), ['document' => 'invoice', 'outcome' => 'failed', 'number' => 'FAC-2026-00001']]], $this->effects->told(), 'whoever issued it hears that its stock did not move');
        self::assertSame([[FailedMove::Invoice, 'FAC-2026-00001']], \array_map(static fn ($f) => [$f->getMove(), $f->getNumber()], $this->failures->failures));
    }

    public function testALineLeftOutIsLoggedAndItsStockKeepersToldWhileTheRestMoves(): void
    {
        $kilogram = Unit::create($this->company, 'KGM', 'Kilogramme', 3, 2, new \DateTimeImmutable());
        [$listener, $logger] = $this->listener(new FakeTransactions());

        $listener($this->issued([
            new InvoicedQuantity($this->laptop->getId(), '1.000', $this->piece->getId()),
            new InvoicedQuantity($this->laptop->getId(), '2.000', $kilogram->getId()),
        ]));

        self::assertCount(1, $this->movements->movements);
        self::assertSame('warning', $logger->logged[0][0]);
        self::assertSame([TellStockKeepers::INVOICE_LINES_LEFT_OUT], \array_map(static fn ($n) => $n->type, $this->notifications->published));
        self::assertSame([['stock.document_not_moved', ['document' => 'invoice', 'outcome' => 'left_out', 'number' => 'FAC-2026-00001']]], \array_map(static fn (array $told): array => [$told[0], $told[2]], $this->effects->told()));
    }

    public function testACreditNoteReturnsOnlyWhatItsReturnedLinesNameToTheInvoiceItCorrectsOnce(): void
    {
        $invoiceId = Uuid::v7();
        [$listener] = $this->listener(new FakeTransactions());
        $listener($this->issued([new InvoicedQuantity($this->laptop->getId(), '5.000', $this->piece->getId())], $invoiceId));
        $sold = \count($this->movements->movements);
        $note = $this->issued([], type: InvoiceType::CreditNote, corrects: $invoiceId, returned: [new InvoicedQuantity($this->laptop->getId(), '2.000', $this->piece->getId())]);

        $listener($note);
        $listener($note);

        self::assertCount($sold + 1, $this->movements->movements, 'an event handled twice moves nothing the second time');
        $back = $this->movements->movements[$sold];
        self::assertSame([StockMovementKind::In, '2.000', StockMovement::SOURCE_CREDIT_NOTE], [$back->getKind(), $back->getQuantity(), $back->getSourceType()]);
        self::assertTrue($note->invoiceId->equals($back->getSourceId()));
        self::assertTrue($invoiceId->equals($back->getReversesSourceId()));
        self::assertSame([], $this->notifications->published);
        self::assertSame([], $this->effects->said, 'what moved as it should is the document\'s own outcome');
    }

    public function testASaleHandledAgainAfterItsMoveStillBringsBackACreditNoteTheFirstRunDidNotSee(): void
    {
        $invoiceId = Uuid::v7();
        [$listener] = $this->listener(new FakeTransactions());
        $note = $this->issued([], type: InvoiceType::CreditNote, corrects: $invoiceId, returned: [new InvoicedQuantity($this->laptop->getId(), '2.000', $this->piece->getId())]);
        $listener($note);
        $sale = $this->issued([new InvoicedQuantity($this->laptop->getId(), '5.000', $this->piece->getId())], $invoiceId);
        $listener($sale);
        $this->creditNotes = [$note];
        $listener($sale);

        self::assertSame(
            [[StockMovementKind::Out, '-5.000'], [StockMovementKind::In, '2.000']],
            \array_map(static fn (StockMovement $movement): array => [$movement->getKind(), $movement->getQuantity()], $this->movements->movements),
            'a sale handled again once its move was made, a worker stopped before its returns ran, still runs them',
        );
    }

    public function testACreditNoteHandledBeforeItsInvoicesSaleReturnsItsGoodsOnceTheSaleIsMovedAndSaysSoOnce(): void
    {
        $invoiceId = Uuid::v7();
        [$listener] = $this->listener(new FakeTransactions());
        $note = $this->issued([], type: InvoiceType::CreditNote, corrects: $invoiceId, returned: [new InvoicedQuantity($this->laptop->getId(), '2.000', $this->piece->getId())]);
        $listener($note);
        self::assertCount(0, $this->movements->movements, 'no sale yet to bring the goods back against');
        self::assertSame([TellStockKeepers::CREDIT_LINES_NOT_RETURNED], \array_map(static fn ($n) => $n->type, $this->notifications->published));
        $this->creditNotes = [$note];

        $sale = $this->issued([new InvoicedQuantity($this->laptop->getId(), '5.000', $this->piece->getId())], $invoiceId);
        $listener($sale);
        $listener($sale);

        self::assertSame(
            [[StockMovementKind::Out, '-5.000', StockMovement::SOURCE_INVOICE, null], [StockMovementKind::In, '2.000', StockMovement::SOURCE_CREDIT_NOTE, $invoiceId->toRfc4122()]],
            \array_map(static fn (StockMovement $movement): array => [$movement->getKind(), $movement->getQuantity(), $movement->getSourceType(), $movement->getReversesSourceId()?->toRfc4122()], $this->movements->movements),
            'the sale, then its credit note\'s return counted against the invoice it corrects, each once',
        );
        self::assertSame(
            [TellStockKeepers::CREDIT_LINES_NOT_RETURNED, TellStockKeepers::CREDIT_LINES_RETURNED],
            \array_map(static fn ($n) => $n->type, $this->notifications->published),
            'what the return could not do was said when it ran, and is said to be done once it is',
        );
    }

    /** A line counted in another unit never comes back by itself: the first notice stands, whatever else came back. */
    public function testAReturnStillMissingALineOnceItsSaleIsMovedNeverSaysTheGoodsCameBack(): void
    {
        $invoiceId = Uuid::v7();
        $kilogram = Unit::create($this->company, 'KGM', 'Kilogramme', 3, 2, new \DateTimeImmutable());
        [$listener] = $this->listener(new FakeTransactions());
        $note = $this->issued([], type: InvoiceType::CreditNote, corrects: $invoiceId, returned: [
            new InvoicedQuantity($this->laptop->getId(), '2.000', $this->piece->getId()),
            new InvoicedQuantity($this->laptop->getId(), '1.000', $kilogram->getId()),
        ]);
        $listener($note);
        $this->creditNotes = [$note];

        $sale = $this->issued([new InvoicedQuantity($this->laptop->getId(), '5.000', $this->piece->getId())], $invoiceId);
        $listener($sale);
        $listener($sale);

        self::assertCount(2, $this->movements->movements, 'the sale and what could come back');
        self::assertSame([TellStockKeepers::CREDIT_LINES_NOT_RETURNED], \array_map(static fn ($n) => $n->type, $this->notifications->published));
    }

    /**
     * Goods sold under a product merged away since come back to the product kept, and count against what that sale left
     * to return: a second credit note of the invoice cannot take back the same goods again.
     */
    public function testCreditNotesOfAProductMergedAwayReturnToTheProductKeptWhatTheSaleLeftOnce(): void
    {
        $invoiceId = Uuid::v7();
        [$listener] = $this->listener(new FakeTransactions());
        $listener($this->issued([new InvoicedQuantity($this->oldLaptop->getId(), '5.000', $this->piece->getId())], $invoiceId));
        $sold = \count($this->movements->movements);
        new \ReflectionProperty(Product::class, 'mergedInto')->setValue($this->oldLaptop, $this->laptop);

        $listener($this->issued([], type: InvoiceType::CreditNote, corrects: $invoiceId, returned: [new InvoicedQuantity($this->oldLaptop->getId(), '3.000', $this->piece->getId())]));
        $listener($this->issued([], type: InvoiceType::CreditNote, corrects: $invoiceId, returned: [new InvoicedQuantity($this->oldLaptop->getId(), '3.000', $this->piece->getId())]));

        $back = \array_slice($this->movements->movements, $sold);
        self::assertSame([['ART-001', '3.000'], ['ART-001', '2.000']], \array_map(static fn (StockMovement $movement): array => [$movement->getProduct()->getReference(), $movement->getQuantity()], $back), 'the second note takes back only the two the first one left');
    }

    public function testACreditNoteWithNoReturnedLineOrNoInvoiceItCorrectsMovesNothing(): void
    {
        [$listener] = $this->listener(new FakeTransactions());
        $line = [new InvoicedQuantity($this->laptop->getId(), '1.000', $this->piece->getId())];

        $listener($this->issued([], type: InvoiceType::CreditNote, corrects: Uuid::v7()));
        $listener($this->issued([], type: InvoiceType::CreditNote, returned: $line));

        self::assertSame([], $this->movements->movements);
    }

    /** A piece received by hand since its sale is in stock already, as a cancelled note's: nothing is left to do, so nobody is told. */
    public function testAPieceReceivedByHandBeforeItsCreditNoteIsLoggedAndNobodyIsAskedForAnything(): void
    {
        $now = new \DateTimeImmutable('2026-09-15 09:00:00');
        $this->laptop->track(ProductTracking::Serial, $now);
        $invoiceId = Uuid::v7();
        [$listener, $logger] = $this->listener(new FakeTransactions());
        $site = StockLocation::defaultOf($this->establishment, $now);
        $serial = StockLot::open($this->laptop, 'SN-1', null, $now);
        $this->movements->save(StockMovement::receipt($this->laptop, $site, '1', null, $now, $serial));
        $this->movements->save(StockMovement::sale($this->laptop, $site, '1', $invoiceId, $now, $serial));
        $this->movements->save(StockMovement::receipt($this->laptop, $site, '1', null, $now, $serial));

        $listener($this->issued([], type: InvoiceType::CreditNote, corrects: $invoiceId, returned: [new InvoicedQuantity($this->laptop->getId(), '1.000', $this->piece->getId(), 'SN-1')]));

        self::assertSame(['1.000', '-1.000', '1.000'], \array_map(static fn (StockMovement $movement): string => $movement->getQuantity(), $this->movements->movements));
        self::assertSame(['notice'], array_column($logger->logged, 0));
        self::assertSame([], $this->notifications->published);
        self::assertSame([], $this->effects->said);
    }

    public function testAReturnThatBroughtNothingBackIsLoggedAndItsStockKeepersToldAndAFailedOneNeverThrows(): void
    {
        $invoiceId = Uuid::v7();
        [$listener, $logger] = $this->listener(new FakeTransactions());

        $listener($this->issued([], type: InvoiceType::CreditNote, corrects: $invoiceId, returned: [new InvoicedQuantity($this->laptop->getId(), '1.000', $this->piece->getId())]));

        self::assertSame([], $this->movements->movements);
        self::assertSame('warning', $logger->logged[0][0]);
        self::assertStringContainsString('FAC-2026-00001', $logger->logged[0][1]);
        self::assertSame([TellStockKeepers::CREDIT_LINES_NOT_RETURNED], \array_map(static fn ($n) => $n->type, $this->notifications->published));
        self::assertSame([['document' => 'credit_note', 'outcome' => 'left_out', 'number' => 'FAC-2026-00001']], \array_map(static fn (array $told): array => $told[2], $this->effects->told()));
        $this->effects->said = [];

        $failing = new class implements Transactions {
            public function run(callable $work): mixed
            {
                throw new \RuntimeException('connection lost');
            }

            public function active(): bool
            {
                return false;
            }
        };
        $this->notifications->published = [];
        [$broken, $brokenLogger] = $this->listener($failing);

        $broken($this->issued([], type: InvoiceType::CreditNote, corrects: $invoiceId, returned: [new InvoicedQuantity($this->laptop->getId(), '1.000', $this->piece->getId())]));

        self::assertSame('error', $brokenLogger->logged[0][0]);
        self::assertSame([TellStockKeepers::CREDIT_MOVED_NO_STOCK], \array_map(static fn ($n) => $n->type, $this->notifications->published));
        self::assertSame([['document' => 'credit_note', 'outcome' => 'failed', 'number' => 'FAC-2026-00001']], \array_map(static fn (array $told): array => $told[2], $this->effects->told()));
        self::assertSame([FailedMove::CreditNote], \array_map(static fn ($f) => $f->getMove(), $this->failures->failures));
    }

    protected function setUp(): void
    {
        $this->notifications = new InMemoryNotifications();
        $this->effects = new InMemoryEffects();
        $this->movements = new InMemoryStockMovements();
        $this->failures = new InMemoryStockMoveFailures();
        $now = new \DateTimeImmutable('2026-09-15 09:00:00');
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->establishment = Establishment::create($this->company, '000', 'Siège', true, $now);
        $this->piece = Unit::create($this->company, 'C62', 'Pièce', 0, 1, $now);
        $this->laptop = Product::create($this->company, 'ART-001', new ProductDetails('Portable', null, ProductKind::Goods, '1250'), $this->piece, null, [], $now);
        $this->fitting = Product::create($this->company, 'ART-002', new ProductDetails('Pose', null, ProductKind::Service, '40'), $this->piece, null, [], $now);
        $this->oldLaptop = Product::create($this->company, 'ART-001B', new ProductDetails('Portable (ancien)', null, ProductKind::Goods, '1250'), $this->piece, null, [], $now);
    }

    /** @return array{MoveStockOnInvoices, object{logged: list<array{string, string}>}} */
    private function listener(Transactions $transactions): array
    {
        $clock = new MockClock('2026-09-15 09:00:00');
        $establishments = new InMemoryEstablishments();
        $establishments->save($this->establishment);
        $products = new InMemoryProducts();
        $products->save($this->laptop);
        $products->save($this->fitting);
        $products->save($this->oldLaptop);
        $settings = new InMemorySettings();
        $settings->save(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $clock->now()));
        $read = new ReadSetting(new ResolveSettings(new SettingCatalog([new BusinessDefaultSettings(\App\Tests\Support\ShippedLanguages::catalogue()), new \App\Module\Inventory\Application\StockSettings\StockPlaceSettings()]), $settings));
        $locations = new InMemoryStockLocations();
        $manage = new ManageStockLocations($locations, $this->movements, $establishments, new InMemoryAuditTrail($transactions), $clock, $transactions, new InMemoryRecordVersions());
        $keep = new KeepStock($this->movements, new InMemoryStockLots(), $locations, $products, $read, $transactions, $clock, new RecordingLiveChanges(), new GoodsGoneSince($this->movements, new NoIssuedInvoices(), new NoSourceDeliveryNotes()));
        $modules = new ModuleStates(new ModuleCatalog([new ProductsModule(), new InventoryModule()]), new InMemoryModuleStates());
        $move = new MoveStockForDeliveryNotes($this->movements, $manage, $establishments, $products, $keep, $modules, $transactions, $clock, new InMemoryProductHomeLocations(), new InMemoryStockLots(), new RecordingLiveChanges(), new \App\Tests\Support\FixedCancelledDeliveryNotes(), $read);
        $memberships = new InMemoryMemberships();
        $memberships->save(new Membership(new User(Email::fromString('keeper@acme.test'), 'Keeper', 'fr', new \DateTimeImmutable()), $this->company, new Role(Role::MEMBER, ['stock.write'], $this->company, new \DateTimeImmutable()), new \DateTimeImmutable()));
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, string}> */
            public array $logged = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $placeholders = [];
                foreach ($context as $key => $value) {
                    $placeholders['{'.$key.'}'] = \is_scalar($value) ? (string) $value : '';
                }
                $this->logged[] = [\is_string($level) ? $level : '', strtr((string) $message, $placeholders)];
            }
        };

        // Which delivery notes an invoice came from is the delivery notes' to say; InventoryTest runs it through the real one.
        $notes = new class implements SourceDeliveryNotes {
            public function ofLines(array $lineIds, Uuid $companyId): array
            {
                return [];
            }

            public function linesOf(Uuid $deliveryNoteId, Uuid $companyId): array
            {
                return [];
            }
        };

        // The credit notes correcting an invoice are the invoices' to say; InventoryTest runs it through the real one.
        $creditNotes = fn (): array => $this->creditNotes;
        $invoices = new class($creditNotes) implements IssuedInvoices {
            /** @param \Closure(): list<InvoiceIssued> $creditNotes */
            public function __construct(private \Closure $creditNotes)
            {
            }

            public function issued(Uuid $companyId, Uuid $invoiceId): ?InvoiceIssued
            {
                return null;
            }

            public function creditNotesOf(Uuid $companyId, Uuid $invoiceId): array
            {
                return ($this->creditNotes)();
            }

            public function sharingGoods(Uuid $companyId, Uuid $invoiceId): array
            {
                return [];
            }

            public function creditNotesOfDeliveredLines(Uuid $companyId, array $deliveryNoteLineIds): array
            {
                return [];
            }
        };

        return [new MoveStockOnInvoices($move, new TellStockKeepers($memberships, $this->notifications, $this->effects, $this->notifications), $logger, $notes, $this->recorded(), $invoices), $logger];
    }

    /**
     * @param list<InvoicedQuantity> $lines
     * @param list<InvoicedQuantity> $returned
     */
    private function issued(array $lines, ?Uuid $invoiceId = null, InvoiceType $type = InvoiceType::Invoice, ?Uuid $corrects = null, array $returned = []): InvoiceIssued
    {
        return new InvoiceIssued($invoiceId ?? Uuid::v7(), $this->company->getId(), $this->establishment->getId(), $type, 'FAC-2026-00001', new \DateTimeImmutable('2026-09-15'), [], $lines, $corrects, $returned);
    }

    /** Where a failed move is recorded, its company known as the real repository knows it. */
    private function recorded(): StockMoveFailures
    {
        $companies = new InMemoryCompanies();
        $companies->save($this->company);

        return new StockMoveFailures($this->failures, $companies, new RecordingLiveChanges(), new FakeTransactions(), new MockClock('2026-09-15 10:00:00'), new InMemoryAuditTrail(new FakeTransactions()));
    }
}
