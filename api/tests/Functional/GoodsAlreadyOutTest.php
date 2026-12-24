<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Inventory\Application\IssuedInvoices;
use App\Module\Invoices\Domain\Event\InvoiceIssued;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * Goods an invoice took out and nobody brought back are not taken out again by the invoice made in its place: its lines
 * are drafted « déjà sorties », which the person may take off, and stock ends right whether or not they come back later.
 */
final class GoodsAlreadyOutTest extends ApiTestCase
{
    private const array SELLER = [
        'invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'delivery_note.read', 'delivery_note.write', 'delivery_note.remove', 'delivery_note.validate',
        'quote.read', 'quote.write', 'stock.read', 'stock.write',
    ];
    private const array SENT_BACK = ['productId', 'description', 'quantity', 'unitId', 'unitPriceNet', 'taxComponentIds', 'lotCode', 'leftWithLineId', 'alreadyOut'];

    private Company $company;
    private Customer $customer;
    private string $productId;
    private string $unitId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        $vat = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany('TVA19', $this->company->getId());
        self::assertNotNull($regime);
        self::assertNotNull($unit);
        self::assertNotNull($vat);
        $now = self::heldNow();
        $this->customer = Customer::create($this->company, 'CLI-0001', self::aTunisianBusiness('Carthage Conseil'), null, $regime, [], $now);
        $product = Product::create($this->company, 'ART-001', new ProductDetails('Tour CNC', null, ProductKind::Goods, '1250'), $unit, null, [$vat->getId()], $now);
        foreach ([$this->customer, $product, new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now)] as $each) {
            $this->em()->persist($each);
        }
        $this->em()->flush();
        $this->productId = $product->getId()->toRfc4122();
        $this->unitId = $unit->getId()->toRfc4122();
        $this->createUser('sales@twes.local', 'password-1234', $this->company, self::SELLER, 'member');
        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    public function testACopyOfAnInvoiceCreditedWithItsGoodsLeftOutTakesNothingOutAgain(): void
    {
        $this->received('10');
        $first = $this->issued($this->draft('6'));
        self::assertSame('4', $this->onHand());
        $this->credited($first, [['6', false]]);
        self::assertSame('4', $this->onHand(), 'nothing came back');
        // Refusing a sale beyond the stock asks nothing of goods that are out already.
        $this->em()->persist(new Setting(SettingAddress::company($this->company()), 'stock.sale_without_stock', 'refuse', self::heldNow()));
        $this->em()->flush();
        $this->getJson($this->path('stock-locations'));
        $this->postJson($this->path('stock-movements'), ['operation' => 'loss', 'productId' => $this->productId, 'locationId' => $this->stringAt($this->jsonList()[0], 'id'), 'quantity' => '4', 'reason' => 'broken', 'note' => null]);
        self::assertResponseIsSuccessful();
        self::assertSame('0', $this->onHand());

        $copy = $this->duplicate($first);
        $line = $this->line($copy);
        self::assertSame([true, '6.000', ['invoiceId' => $first, 'number' => $this->numberOf($first)]], [$line['alreadyOut'], $line['alreadyOutQuantity'], $line['leftWithInvoice']]);
        $this->issued($copy);

        self::assertSame('0', $this->onHand(), 'the goods it bills left with the invoice before it');
        $line = $this->line($copy);
        self::assertSame([true, '6.000'], [$line['alreadyOut'], $line['alreadyOutQuantity']], 'an issued invoice keeps what it said');
        self::assertSame([], $this->json()['deliveries'] ?? null, 'nothing of it is left to deliver');
    }

    /** The question asked of a credit note of such an invoice: the goods came back, or they did not. */
    public function testACreditNoteOfGoodsAlreadyOutBringsThemBackOnceWhenTheyCameBack(): void
    {
        $this->received('10');
        $first = $this->issued($this->draft('6'));
        $this->credited($first, [['6', false]]);
        $second = $this->issued($this->duplicate($first));

        // Credited without its goods, they stay out, and a copy of it finds them so in its turn.
        $this->credited($second, [['6', false]]);
        self::assertSame('4', $this->onHand());
        $third = $this->duplicate($second);
        self::assertSame([true, '6.000'], [$this->line($third)['alreadyOut'], $this->line($third)['alreadyOutQuantity']]);
        $this->issued($third);
        self::assertSame('4', $this->onHand());

        // Credited with its goods, they come back though it took none out itself: they left with the first.
        $credit = $this->credited($third, [['6', true]]);
        self::assertSame('10', $this->onHand());
        self::assertFalse($this->line($this->duplicate($third))['alreadyOut'], 'they are in stock: a new sale takes them out');

        // The first sale's stock move, made late, runs again the return that had found no sale.
        $issued = static::getContainer()->get(IssuedInvoices::class)->creditNotesOf($this->company->getId(), Uuid::fromString($first));
        self::assertContains($credit, array_map(static fn (InvoiceIssued $each): string => $each->invoiceId->toRfc4122(), $issued));
    }

    public function testGoodsThatCameBackAreTakenOutByTheCopy(): void
    {
        $this->received('10');
        $first = $this->issued($this->draft('6'));
        $this->credited($first, [['6', true]]);
        self::assertSame('10', $this->onHand());

        $copy = $this->duplicate($first);
        self::assertSame([false, null, null], [$this->line($copy)['alreadyOut'], $this->line($copy)['leftWithLineId'], $this->line($copy)['alreadyOutQuantity']]);
        $this->issued($copy);
        self::assertSame('4', $this->onHand());

        // An invoice still standing bills its goods: a copy of it is another sale.
        self::assertFalse($this->line($this->duplicate($copy))['alreadyOut']);
    }

    public function testOnlyWhatIsStillOutIsCountedAndTheRestLeaves(): void
    {
        $this->received('10');
        $first = $this->issued($this->draft('6'));
        $this->credited($first, [['2', true], ['4', false]]);
        self::assertSame('6', $this->onHand());

        $copy = $this->duplicate($first);
        self::assertSame([true, '4.000'], [$this->line($copy)['alreadyOut'], $this->line($copy)['alreadyOutQuantity']]);
        $this->issued($copy);
        self::assertSame('4', $this->onHand(), 'the two that came back leave again');
        self::assertSame([['6', '2.000']], array_map(static fn (array $each): array => ['6', $each['quantity']], $this->listOf($this->json(), 'deliveries')), 'and are what is left to deliver');

        // Everything it bills comes back: what it took out, and what the first had.
        $this->credited($copy, [['6', true]]);
        self::assertSame('10', $this->onHand());
    }

    /** Two copies of one credited invoice bill twice what left once: the second is a sale of its own. */
    public function testTheSamePiecesAreCountedOutOnceOnly(): void
    {
        $this->received('20');
        $first = $this->issued($this->draft('6'));
        $this->credited($first, [['6', false]]);
        $one = $this->duplicate($first);
        $two = $this->duplicate($first);
        $this->issued($one);
        self::assertSame('14', $this->onHand());

        self::assertSame([true, '0.000'], [$this->line($two)['alreadyOut'], $this->line($two)['alreadyOutQuantity']], 'its draft says that none of it is out any more');
        $this->issued($two);
        self::assertSame('8', $this->onHand());
        self::assertFalse($this->line($this->duplicate($first))['alreadyOut']);
    }

    /** An invoice still standing bills its own sale: a copy of it is another, though some of its goods are still out. */
    public function testACopyOfAStandingInvoiceIsAnotherSale(): void
    {
        $this->received('10');
        $first = $this->issued($this->draft('6'));
        $this->credited($first, [['6', false]]);
        $second = $this->duplicate($first);
        $this->revised($second, [[...$this->line($second), 'quantity' => '4']]);
        self::assertResponseIsSuccessful();
        $this->issued($second);

        $line = $this->line($this->duplicate($second));
        self::assertSame([false, null], [$line['alreadyOut'], $line['leftWithLineId']]);
        self::assertSame([true, '2.000'], [$this->line($this->duplicate($first))['alreadyOut'], $this->line($this->duplicate($first))['alreadyOutQuantity']], 'the two still out are found by a copy of the one credited');
    }

    public function testTheDraftMayTakeTheMarkOffAndPutItBackButNeverInventIt(): void
    {
        $this->received('20');
        $first = $this->issued($this->draft('6'));
        $this->credited($first, [['6', false]]);
        $copy = $this->duplicate($first);
        $line = $this->line($copy);

        $this->revised($copy, [[...$line, 'alreadyOut' => false]]);
        self::assertResponseIsSuccessful();
        self::assertSame([false, '6.000'], [$this->line($copy)['alreadyOut'], $this->line($copy)['alreadyOutQuantity']], 'what may be counted out is still said');
        $this->revised($copy, [[...$line, 'alreadyOut' => true]]);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->line($copy)['alreadyOut']);

        // Two lines of the same goods share what is out.
        $this->revised($copy, [[...$line, 'quantity' => '5'], [...$line, 'quantity' => '3']]);
        self::assertResponseIsSuccessful();
        self::assertSame(['6.000', '1.000'], array_column($this->listOf($this->json(), 'lines'), 'alreadyOutQuantity'));

        $other = $this->product('ART-002');
        foreach ([
            'for another product' => [[...$line, 'productId' => $other], 'leftWithLineId', 'left_with_not_drafted'],
            'where the draft never named one' => [[...$line, 'leftWithLineId' => '0192c3a4-0000-7000-8000-000000000000'], 'leftWithLineId', 'left_with_not_drafted'],
            'where nothing says with what they left' => [[...$line, 'leftWithLineId' => null], 'alreadyOut', 'already_out_unknown'],
        ] as $case => [$sent, $field, $reason]) {
            $this->revised($copy, [$sent]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $case);
            self::assertSame($reason, $this->refusalOf('lines[0].'.$field)[0], $case);
        }

        // Taken off, the goods are another delivery: they leave with it.
        $this->revised($copy, [[...$line, 'alreadyOut' => false]]);
        self::assertResponseIsSuccessful();
        $this->issued($copy);
        self::assertSame('8', $this->onHand());
    }

    public function testAQuoteInvoicedAgainFindsItsGoodsAlreadyOut(): void
    {
        $this->received('10');
        $this->postJson($this->path('quotes'), ['customerId' => $this->customer->getId()->toRfc4122(), 'establishmentId' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'lines' => [
            ['productId' => $this->productId, 'quantity' => '6'],
            ['description' => 'Pose', 'quantity' => '1', 'unitId' => $this->unitId, 'unitPriceNet' => '40', 'taxComponentIds' => []],
        ]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $quote = $this->path('quotes', $this->stringAt($this->json(), 'id'));
        $this->postJson($quote.'/send', null);
        $this->postJson($quote.'/accept', ['answeredOn' => null]);
        self::assertResponseIsSuccessful();
        $first = $this->invoiced($quote);
        self::assertSame([false, false], array_column($this->lines($first), 'alreadyOut'));
        $this->issued($first);
        self::assertSame('4', $this->onHand());
        $this->postJson($this->path('invoices', $first).'/credit-notes', ['creditNoteReason' => 'Erreur de client']);
        $this->issued($this->stringAt($this->json(), 'id'));

        $again = $this->invoiced($quote);
        self::assertSame([true, false], array_column($this->lines($again), 'alreadyOut'), 'the goods, never the service');
        $this->issued($again);
        self::assertSame('4', $this->onHand());
    }

    /** Goods a delivery note handed over are out as those an invoice took out itself are. */
    public function testGoodsADeliveryNoteHandedOverAreFoundOutToo(): void
    {
        $this->received('10');
        $this->postJson($this->path('delivery-notes'), ['customerId' => $this->customer->getId()->toRfc4122(), 'establishmentId' => null, 'deliveryDate' => null, 'customerReference' => null, 'remarksPrinted' => null, 'notesInternal' => null, 'lines' => [['productId' => $this->productId, 'quantity' => '6']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $note = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path('delivery-notes', $note).'/validate', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path('invoices').'/from-delivery-notes', ['deliveryNoteIds' => [$note]]);
        self::assertResponseIsSuccessful();
        $first = $this->issued($this->stringAt($this->json(), 'id'));
        $this->credited($first, [['6', false]]);
        self::assertSame('4', $this->onHand());

        $copy = $this->duplicate($first);
        self::assertSame([true, '6.000'], [$this->line($copy)['alreadyOut'], $this->line($copy)['alreadyOutQuantity']]);
        $this->issued($copy);
        self::assertSame('4', $this->onHand());
        $this->credited($copy, [['6', true]]);
        self::assertSame('10', $this->onHand());
    }

    /** A piece already out is not asked its number again, and the one that left is the one that comes back. */
    public function testASerialAlreadyOutIsNotAskedAgainAndComesBackUnderItsNumber(): void
    {
        $product = $this->em()->find(Product::class, $this->productId);
        self::assertNotNull($product);
        $product->track(ProductTracking::Serial, self::heldNow());
        $this->em()->flush();
        $this->received('1', 'SN-1');
        $first = $this->issued($this->draft('1', 'SN-1'));
        self::assertSame('0', $this->onHand());
        $this->credited($first, [['1', false]]);

        $copy = $this->duplicate($first);
        self::assertSame([true, null], [$this->line($copy)['alreadyOut'], $this->line($copy)['lotCode']]);
        $this->issued($copy);
        self::assertSame('0', $this->onHand());
        $this->credited($copy, [['1', true]]);
        self::assertSame(['SN-1' => '1'], $this->em()->getConnection()->fetchAllKeyValue('SELECT l.code, SUM(m.quantity)::numeric(14, 0)::text FROM stock_movement m JOIN stock_lot l ON l.id = m.lot_id WHERE m.product_id = ? GROUP BY l.code', [$this->productId]));
    }

    private function company(): Company
    {
        return $this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('The company is stored.');
    }

    private function product(string $reference): string
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);
        $product = Product::create($this->company(), $reference, new ProductDetails('Fraiseuse', null, ProductKind::Goods, '900'), $unit, null, [], self::heldNow());
        $this->em()->persist($product);
        $this->em()->flush();

        return $product->getId()->toRfc4122();
    }

    private function received(string $quantity, ?string $lot = null): void
    {
        $this->getJson($this->path('stock-locations'));
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->productId, 'locationId' => $this->stringAt($this->jsonList()[0], 'id'), 'quantity' => $quantity, ...(null === $lot ? [] : ['lotCode' => $lot])]);
        self::assertResponseIsSuccessful();
    }

    private function draft(string $quantity, ?string $lot = null): string
    {
        $this->postJson($this->path('invoices'), $this->invoice([['productId' => $this->productId, 'quantity' => $quantity, 'lotCode' => $lot]]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /** @param list<array<string, mixed>> $lines */
    private function revised(string $id, array $lines): void
    {
        $this->sendJson('PUT', $this->path('invoices', $id), ['version' => $this->storedVersion('invoice', $id), ...$this->invoice(array_map(static fn (array $line): array => array_intersect_key($line, array_flip(self::SENT_BACK)), $lines))]);
    }

    /**
     * @param list<array<string, mixed>> $lines
     *
     * @return array<string, mixed>
     */
    private function invoice(array $lines): array
    {
        return ['customerId' => $this->customer->getId()->toRfc4122(), 'establishmentId' => null, 'supplyDate' => null, 'paymentTermsDays' => null, 'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'documentTaxComponentIds' => [], 'lines' => $lines];
    }

    private function issued(string $id): string
    {
        $this->postJson($this->path('invoices', $id).'/issue', null);
        self::assertResponseIsSuccessful();

        return $id;
    }

    private function duplicate(string $id): string
    {
        $this->postJson($this->path('invoices', $id).'/duplicate', null);
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->json(), 'id');
    }

    private function invoiced(string $quote): string
    {
        $this->postJson($quote.'/invoice', null);
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->json(), 'invoiceId');
    }

    /**
     * One issued credit note for each part of the invoice's line, saying whether it came back; the last one's id.
     *
     * @param non-empty-list<array{string, bool}> $parts
     */
    private function credited(string $invoiceId, array $parts): string
    {
        $line = $this->line($invoiceId);
        foreach ($parts as [$quantity, $returned]) {
            $this->postJson($this->path('invoices', $invoiceId).'/credit-notes', ['creditNoteReason' => 'Erreur']);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $id = $this->stringAt($this->json(), 'id');
            $this->sendJson('PUT', $this->path('invoices', $id), ['version' => $this->storedVersion('invoice', $id), ...$this->invoice([['productId' => $this->productId, 'quantity' => $quantity, 'returned' => $returned, 'creditedLineId' => $line['id']]])]);
            self::assertResponseIsSuccessful();
            $this->issued($id);
        }

        return $id;
    }

    /** @return array<string, mixed> its first line */
    private function line(string $invoiceId): array
    {
        return $this->lines($invoiceId)[0];
    }

    /** @return list<array<string, mixed>> */
    private function lines(string $invoiceId): array
    {
        $this->getJson($this->path('invoices', $invoiceId));
        self::assertResponseIsSuccessful();

        return $this->listOf($this->json(), 'lines');
    }

    private function numberOf(string $invoiceId): mixed
    {
        return $this->em()->getConnection()->fetchOne('SELECT number FROM invoice WHERE id = ?', [$invoiceId]);
    }

    private function onHand(): string
    {
        $sum = $this->em()->getConnection()->fetchOne('SELECT COALESCE(SUM(quantity), 0)::numeric(14, 0)::text FROM stock_movement WHERE product_id = ?', [$this->productId]);
        self::assertIsString($sum);

        return $sum;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<array<string, mixed>>
     */
    private function listOf(array $body, string $key): array
    {
        $list = [];
        foreach ($this->arrayAt($body, $key) as $item) {
            self::assertIsArray($item);
            $row = [];
            foreach ($item as $name => $value) {
                $row[(string) $name] = $value;
            }
            $list[] = $row;
        }

        return $list;
    }

    private function path(string $resource, ?string $id = null): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$resource.(null === $id ? '' : '/'.$id);
    }
}
