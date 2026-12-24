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
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Identity\Domain\Model\User;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tenancy\Infrastructure\ApiPlatform\Security\ShortSaleConsents;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * « Sortie sans stock enregistré »: a sale taking more than the stock recorded, read when a delivery note is validated and
 * when an invoice is issued with its own lines, never while either is a draft. Allowed by default, where the sale goes
 * below zero and « À surveiller » shows it; confirmed by whoever may; or refused, naming each short line.
 */
final class SaleWithoutStockTest extends ApiTestCase
{
    private const string KEY = 'stock.sale_without_stock';
    private const string SELL_SHORT = 'stock.sell_short';
    private const string OTHER_UNIT = 'stock.line_in_other_unit';
    private const string NAMED_LOT = 'stock.named_lot_unavailable';
    private const array SELLING = ['stock.read', 'stock.write', 'delivery_note.read', 'delivery_note.write', 'delivery_note.validate', 'invoice.read', 'invoice.write', 'invoice.issue'];

    private Company $company;
    private string $establishmentId;
    private string $laptopId;
    private string $supportId;
    private string $consumableId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->establishmentId = static::getContainer()->get(EstablishmentRepository::class)->ofCompany($this->company->getId())[0]->getId()->toRfc4122();
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($piece);
        $now = self::heldNow();
        $laptop = Product::create($this->company, 'ART-001', new ProductDetails('Portable 14"', null, ProductKind::Goods, '1250'), $piece, null, [], $now);
        $support = Product::create($this->company, 'SRV-001', new ProductDetails('Assistance', null, ProductKind::Service, '50'), $piece, null, [], $now);
        $consumable = Product::create($this->company, 'ART-009', new ProductDetails('Cartouche encre', null, ProductKind::Goods, '30'), $piece, null, [], $now);
        $this->em()->persist($laptop);
        $this->em()->persist($support);
        $this->em()->persist($consumable);
        $this->em()->persist(new Setting(SettingAddress::company($this->company), 'article.stock_tracking', true, $now));
        $this->em()->persist(new Setting(SettingAddress::product($this->company, $consumable->getId()), 'article.stock_tracking', false, $now));
        $this->em()->flush();
        $this->laptopId = $laptop->getId()->toRfc4122();
        $this->supportId = $support->getId()->toRfc4122();
        $this->consumableId = $consumable->getId()->toRfc4122();
    }

    public function testByDefaultASaleBeyondTheStockGoesThroughAtBothMoments(): void
    {
        $this->signedIn(self::SELLING);
        $this->received('2');
        $customerId = $this->customer();

        $this->postJson($this->path('delivery-notes', $this->draftNote($customerId, '3')).'/validate', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path('invoices', $this->draftInvoice($customerId, '3')).'/issue', null);
        self::assertResponseIsSuccessful();

        self::assertSame(['-4.000'], array_column($this->levels(), 'quantity'));
    }

    public function testRefusedASaleNamesItsShortLinesTakesNoNumberAndMovesNothing(): void
    {
        $this->signedIn([...self::SELLING, self::SELL_SHORT]);
        $this->set(static fn (Company $c): SettingAddress => SettingAddress::company($c), 'refuse');
        $this->received('2');
        $customerId = $this->customer();
        $lines = [
            ['productId' => $this->supportId, 'quantity' => '1'],
            ['productId' => $this->laptopId, 'quantity' => '3'],
            ['productId' => $this->consumableId, 'quantity' => '5'],
        ];

        // A draft is never refused: its line stays red until it is sold.
        $noteId = $this->draftNote($customerId, '3', $lines);
        $invoiceId = $this->draftInvoice($customerId, '3', $lines);

        foreach (['delivery-notes' => $noteId, 'invoices' => $invoiceId] as $resource => $id) {
            $act = 'delivery-notes' === $resource ? ['/validate', '/validate-and-deliver'] : ['/issue'];
            foreach ($act as $path) {
                // Confirming changes nothing where the answer is to refuse.
                foreach (['', '?shortOfStock=confirmed'] as $query) {
                    // Validating and delivering at once takes what the delivery says, which may be nothing.
                    $this->postJson($this->path($resource, $id).$path.$query, '/validate-and-deliver' === $path ? [] : null);
                    self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $resource.$path.$query);
                    $refusals = $this->refusals();
                    self::assertSame([[
                        'propertyPath' => 'lines[1].quantity',
                        'reason' => 'stock_short',
                        'params' => ['product' => 'ART-001', 'name' => 'Portable 14"', 'wanted' => '3.000', 'on_hand' => '2.000', 'unit' => $this->unitName(), 'product_id' => $this->laptopId, 'location_id' => $this->defaultLocationId()],
                    ]], $refusals, $resource.$path.$query);
                }
            }
            $this->getJson($this->path($resource, $id));
            self::assertSame('draft', $this->stringAt($this->json(), 'status'));
            self::assertNull($this->json()['number'] ?? null);
        }
        self::assertSame(['2.000'], array_column($this->levels(), 'quantity'));

        // What the stock covers is sold as ever.
        $this->postJson($this->path('delivery-notes', $this->draftNote($customerId, '2')).'/validate', null);
        self::assertResponseIsSuccessful();
    }

    /** A line counted in another unit than its product's stock moves nothing and is said, by default, at both moments. */
    public function testByDefaultALineInAnotherUnitThanItsStockIsSoldAndMovesNothing(): void
    {
        $this->signedIn(self::SELLING);
        $this->received('2');
        $customerId = $this->customer();
        $hours = [['productId' => $this->laptopId, 'quantity' => '1', 'unitId' => $this->unitIdOf('HUR')]];

        $this->postJson($this->path('delivery-notes', $this->draftNote($customerId, '1', $hours)).'/validate', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path('invoices', $this->draftInvoice($customerId, '1', $hours)).'/issue', null);
        self::assertResponseIsSuccessful();

        self::assertSame(['2.000'], array_column($this->levels(), 'quantity'));
    }

    /**
     * Where the company refuses it (stock.line_in_other_unit), a line of a product whose stock is kept, counted in another
     * unit than that stock, is refused when the sale is made, never while it is a draft: no number, nothing moved. A line
     * of a product whose stock is not kept is sold as ever, whatever its unit.
     */
    public function testWhereTheCompanyRefusesItALineInAnotherUnitIsRefusedAtTheSale(): void
    {
        $this->signedIn(self::SELLING);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->em()->persist(new Setting(SettingAddress::company($company), self::OTHER_UNIT, 'refuse', self::heldNow()));
        $this->em()->flush();
        $this->received('2');
        $customerId = $this->customer();
        $lines = [
            ['productId' => $this->consumableId, 'quantity' => '1', 'unitId' => $this->unitIdOf('HUR')],
            ['productId' => $this->laptopId, 'quantity' => '1', 'unitId' => $this->unitIdOf('HUR')],
        ];
        $noteId = $this->draftNote($customerId, '1', $lines);
        $invoiceId = $this->draftInvoice($customerId, '1', $lines);

        foreach (['delivery-notes' => $noteId, 'invoices' => $invoiceId] as $resource => $id) {
            foreach ('delivery-notes' === $resource ? ['/validate', '/validate-and-deliver'] : ['/issue'] as $act) {
                $this->postJson($this->path($resource, $id).$act, '/validate-and-deliver' === $act ? [] : null);
                self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $resource.$act);
                self::assertSame([[
                    'propertyPath' => 'lines[1].unitId',
                    'reason' => 'stock_unit_differs',
                    'params' => ['product' => 'ART-001', 'name' => 'Portable 14"', 'unit' => $this->unitName()],
                ]], $this->refusals(), $resource.$act);
            }
            $this->getJson($this->path($resource, $id));
            self::assertSame('draft', $this->stringAt($this->json(), 'status'));
            self::assertNull($this->json()['number'] ?? null);
        }
        self::assertSame(['2.000'], array_column($this->levels(), 'quantity'));

        $this->postJson($this->path('delivery-notes', $this->draftNote($customerId, '1', [$lines[0], ['productId' => $this->laptopId, 'quantity' => '1']])).'/validate', null);
        self::assertResponseIsSuccessful('a line in the stock\'s own unit, and one whose stock is not kept, are sold as ever');
    }

    /** A line naming a lot takes that lot alone: what it cannot hand over moves nothing and is said, by default. */
    public function testByDefaultALineNamingALotThatCannotHandItOverIsSoldAndTakesOnlyWhatTheLotHolds(): void
    {
        $this->signedIn(self::SELLING);
        $customerId = $this->customer();
        $glue = $this->lotTracked();
        $this->receivedInLot($glue, 'G1', '2', '+60 days');
        $this->receivedInLot($glue, 'G2', '5', '+90 days');

        $this->postJson($this->path('delivery-notes', $this->draftNote($customerId, '3', [['productId' => $glue, 'quantity' => '3', 'lotCode' => 'G1'], ['productId' => $glue, 'quantity' => '1', 'lotCode' => 'G9']])).'/validate', null);
        self::assertResponseIsSuccessful();

        self::assertSame(['G1' => '0.000', 'G2' => '5.000'], $this->lotLevels($glue), 'the lot named, never another in its place');
    }

    /** Two lines that end on the same lot, one naming it and one not, or both naming it in another case, take from it once. */
    public function testLinesEndingOnTheSameLotTakeTheirSumFromItWhateverTheRule(): void
    {
        $this->signedIn(self::SELLING);
        $customerId = $this->customer();
        $glue = $this->lotTracked();
        $this->receivedInLot($glue, 'G1', '10', '+60 days');
        $named = static fn (?string $first, ?string $second): array => [['productId' => $glue, 'quantity' => '2', 'lotCode' => $first], ['productId' => $glue, 'quantity' => '1', 'lotCode' => $second]];

        $this->postJson($this->path('invoices', $this->draftInvoice($customerId, '3', $named('G1', null))).'/issue', null);
        self::assertResponseIsSuccessful();
        self::assertSame(['G1' => '7.000'], $this->lotLevels($glue), 'the invoice took both its lines');

        $this->postJson($this->path('delivery-notes', $this->draftNote($customerId, '3', $named('G1', 'g1'))).'/validate', null);
        self::assertResponseIsSuccessful();
        self::assertSame(['G1' => '4.000'], $this->lotLevels($glue), 'the note too');

        $this->set(static fn (Company $c): SettingAddress => SettingAddress::company($c), 'refuse');
        $this->postJson($this->path('invoices', $this->draftInvoice($customerId, '3', $named(null, 'G1'))).'/issue', null);
        self::assertResponseIsSuccessful();
        self::assertSame(['G1' => '1.000'], $this->lotLevels($glue), 'and a sale taken inside its own transaction');
        self::assertSame(['-3.000', '-3.000', '-3.000'], $this->em()->getConnection()->fetchFirstColumn("SELECT quantity FROM stock_movement WHERE kind = 'out' AND product_id = ?", [$glue]), 'one movement a document');
    }

    /**
     * Where the company refuses it (stock.named_lot_unavailable), a sale whose line names a lot that cannot hand over what
     * it says is refused when made, read under the stock's locks, even where any sale beyond the stock is allowed: each
     * such line named on its lot, nothing moved, no number. Another lot is never taken in its place.
     */
    public function testWhereTheCompanyRefusesItANamedLotThatCannotHandOverRefusesTheSale(): void
    {
        $this->signedIn(self::SELLING);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->em()->persist(new Setting(SettingAddress::company($company), self::NAMED_LOT, 'refuse', self::heldNow()));
        $this->em()->flush();
        $this->received('2');
        $customerId = $this->customer();
        $glue = $this->lotTracked();
        $this->receivedInLot($glue, 'G1', '2', '+60 days');
        $this->receivedInLot($glue, 'G2', '5', '+90 days');
        $this->receivedInLot($glue, 'OLD', '1', '-3 days');
        $location = $this->defaultLocationCode();
        $lines = [
            ['productId' => $this->laptopId, 'quantity' => '1'],
            ['productId' => $glue, 'quantity' => '3', 'lotCode' => 'G1'],
            ['productId' => $glue, 'quantity' => '1', 'lotCode' => 'OLD'],
            ['productId' => $glue, 'quantity' => '1', 'lotCode' => 'G9'],
        ];
        $noteId = $this->draftNote($customerId, '1', $lines);
        $invoiceId = $this->draftInvoice($customerId, '1', $lines);
        $glueNamed = ['product' => 'ART-020', 'name' => 'Colle'];

        foreach (['delivery-notes' => $noteId, 'invoices' => $invoiceId] as $resource => $id) {
            foreach ('delivery-notes' === $resource ? ['/validate', '/validate-and-deliver'] : ['/issue'] as $act) {
                $this->postJson($this->path($resource, $id).$act, '/validate-and-deliver' === $act ? [] : null);
                self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $resource.$act);
                self::assertSame([
                    ['propertyPath' => 'lines[1].lotCode', 'reason' => 'lot_not_here', 'params' => [...$glueNamed, 'lot' => 'G1', 'missing' => '1.000', 'unit' => $this->unitName(), 'location' => $location]],
                    ['propertyPath' => 'lines[2].lotCode', 'reason' => 'lot_expired', 'params' => [...$glueNamed, 'lot' => 'OLD']],
                    ['propertyPath' => 'lines[3].lotCode', 'reason' => 'lot_not_here', 'params' => [...$glueNamed, 'lot' => 'G9', 'missing' => '1.000', 'unit' => $this->unitName(), 'location' => $location]],
                ], $this->refusals(), $resource.$act);
            }
            $this->getJson($this->path($resource, $id));
            self::assertSame('draft', $this->stringAt($this->json(), 'status'));
            self::assertNull($this->json()['number'] ?? null);
        }
        self::assertSame(['2.000'], array_column($this->levels(), 'quantity'), 'nothing of the sale moved');
        self::assertSame(['G1' => '2.000', 'G2' => '5.000', 'OLD' => '1.000'], $this->lotLevels($glue));

        $this->postJson($this->path('invoices', $this->draftInvoice($customerId, '1', [$lines[0], ['productId' => $glue, 'quantity' => '2', 'lotCode' => 'g1'], ['productId' => $glue, 'quantity' => '1']])).'/issue', null);
        self::assertResponseIsSuccessful('a lot that holds the line, named in any case, and a line naming none are sold as ever');
        self::assertSame(['G1' => '0.000', 'G2' => '4.000', 'OLD' => '1.000'], $this->lotLevels($glue));
    }

    /**
     * Refused, a sale takes its stock out inside its own transaction; a line no lot holds is still sold and told to whoever
     * keeps the stock, once: by that take-out when it moved the rest, by the move after the commit when it moved nothing.
     */
    public function testRefusedASaleTellsTheKeepersOnceOfALineNoLotHolds(): void
    {
        $this->signedIn(self::SELLING);
        $this->set(static fn (Company $c): SettingAddress => SettingAddress::company($c), 'refuse');
        $this->received('2');
        $customerId = $this->customer();
        $glue = $this->lotTracked();
        $told = [];
        foreach (['delivery-notes' => '/validate', 'invoices' => '/issue'] as $resource => $act) {
            foreach ([[['productId' => $this->laptopId, 'quantity' => '1'], ['productId' => $glue, 'quantity' => '1']], [['productId' => $glue, 'quantity' => '1']]] as $lines) {
                $id = 'invoices' === $resource ? $this->draftInvoice($customerId, '1', $lines) : $this->draftNote($customerId, '1', $lines);
                $this->postJson($this->path($resource, $id).$act, null);
                self::assertResponseIsSuccessful($resource);
                $told[] = $this->stringAt($this->json(), 'number');
            }
        }

        $notices = $this->em()->getConnection()->fetchFirstColumn(
            "SELECT payload->>'number' FROM inbox_item WHERE type IN ('stock.delivery_note_lines_left_out', 'stock.invoice_lines_left_out') ORDER BY payload->>'number'",
        );
        sort($told);
        self::assertSame($told, $notices, 'each sale told once');
        self::assertSame(['0.000'], array_column($this->levels(), 'quantity'), 'the laptops moved under the lock');
    }

    public function testToConfirmASaleIsAskedThenTakenOnceConfirmed(): void
    {
        $this->signedIn([...self::SELLING, self::SELL_SHORT]);
        $this->set(static fn (Company $c): SettingAddress => SettingAddress::company($c), 'confirm');
        $this->received('2');
        $customerId = $this->customer();
        $noteId = $this->draftNote($customerId, '3');
        $invoiceId = $this->draftInvoice($customerId, '3');

        // The invoice is asked after the note's confirmed sale left the place below zero.
        foreach (['delivery-notes' => [$noteId, '/validate', '2.000'], 'invoices' => [$invoiceId, '/issue', '-1.000']] as $resource => [$id, $path, $onHand]) {
            $this->postJson($this->path($resource, $id).$path, null);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $resource);
            [$reason, $params] = $this->refusalOf('lines[0].quantity');
            self::assertSame('stock_short_to_confirm', $reason, $resource);
            self::assertIsArray($params);
            self::assertSame(['3.000', $onHand], [$params['wanted'] ?? null, $params['on_hand'] ?? null]);

            $this->postJson($this->path($resource, $id).$path.'?shortOfStock=confirmed', null);
            self::assertResponseIsSuccessful($resource);
        }
        self::assertSame(['-4.000'], array_column($this->levels(), 'quantity'));
    }

    public function testToConfirmWithoutTheRightToConfirmASaleIsRefused(): void
    {
        $this->signedIn(self::SELLING);
        $this->set(static fn (Company $c): SettingAddress => SettingAddress::company($c), 'confirm');
        $this->received('2');
        $customerId = $this->customer();

        $this->postJson($this->path('delivery-notes', $this->draftNote($customerId, '3')).'/validate?shortOfStock=confirmed', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('stock_short', $this->refusalOf('lines[0].quantity')[0]);
        $this->postJson($this->path('invoices', $this->draftInvoice($customerId, '3')).'/issue?shortOfStock=confirmed', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('stock_short', $this->refusalOf('lines[0].quantity')[0]);
    }

    public function testAConsentOtherThanConfirmedIsRefusedOnItsParameter(): void
    {
        $this->signedIn(self::SELLING);
        $customerId = $this->customer();

        $this->postJson($this->path('delivery-notes', $this->draftNote($customerId, '1')).'/validate?shortOfStock=yes', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        // The route's own constraint refuses it first, on its parameter, in the words of a choice there is not.
        self::assertSame(['unknown_choice', []], $this->refusalOf(ShortSaleConsents::QUERY));
    }

    public function testAnEstablishmentThenARoleSayOtherwiseThanTheCompany(): void
    {
        $user = $this->signedIn(self::SELLING);
        $this->set(static fn (Company $c): SettingAddress => SettingAddress::company($c), 'refuse');
        $this->set(fn (Company $c): SettingAddress => SettingAddress::establishment($c, Uuid::fromString($this->establishmentId)), 'allow');
        $this->received('2');
        $customerId = $this->customer();

        $this->postJson($this->path('delivery-notes', $this->draftNote($customerId, '3')).'/validate', null);
        self::assertResponseIsSuccessful('the establishment allows what the company refuses');

        $this->set(fn (Company $c): SettingAddress => SettingAddress::role($c, $this->roleOf($user)), 'refuse');
        $this->postJson($this->path('invoices', $this->draftInvoice($customerId, '1')).'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'the role refuses what its establishment allows');
        [$reason, $params] = $this->refusalOf('lines[0].quantity');
        self::assertIsArray($params);
        self::assertSame(['stock_short', '1.000', '-1.000'], [$reason, $params['wanted'] ?? null, $params['on_hand'] ?? null], 'on hand as recorded, below zero after the first sale');
    }

    /** @param \Closure(Company): SettingAddress $address */
    private function set(\Closure $address, string $answer): void
    {
        // Read afresh: the test client reboots the kernel between requests, which leaves the company set up detached.
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->em()->persist(new Setting($address($company), self::KEY, $answer, self::heldNow()));
        $this->em()->flush();
    }

    /** A product kept by lots, none received: what a sale takes of it is in no lot, so it is said and never moved. */
    private function lotTracked(): string
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $piece = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $company->getId());
        self::assertNotNull($piece);
        $now = self::heldNow();
        $glue = Product::create($company, 'ART-020', new ProductDetails('Colle', null, ProductKind::Goods, '5'), $piece, null, [], $now);
        $glue->track(ProductTracking::Lot, $now);
        $this->em()->persist($glue);
        $this->em()->flush();

        return $glue->getId()->toRfc4122();
    }

    private function receivedInLot(string $productId, string $lot, string $quantity, string $expires): void
    {
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $productId, 'locationId' => $this->defaultLocationId(), 'quantity' => $quantity, 'lotCode' => $lot, 'lotExpiresOn' => self::dayAsDate($this->company, $expires)->format('Y-m-d')]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $lot);
    }

    /** @return array<string, string> what each lot of the product holds, by its code */
    private function lotLevels(string $productId): array
    {
        $this->getJson($this->path('stock-levels').'?productId='.$productId);
        self::assertResponseIsSuccessful();
        $levels = [];
        foreach ($this->jsonList() as $row) {
            $levels[$this->stringAt($row, 'lotCode')] = $this->stringAt($row, 'quantity');
        }
        ksort($levels);

        return $levels;
    }

    private function defaultLocationCode(): string
    {
        $this->getJson($this->path('stock-locations'));
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->jsonList()[0], 'code');
    }

    private function received(string $quantity): void
    {
        $this->postJson($this->path('stock-movements'), ['operation' => 'receive', 'productId' => $this->laptopId, 'locationId' => $this->defaultLocationId(), 'quantity' => $quantity]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    /** @param list<array<string, mixed>>|null $lines */
    private function draftNote(string $customerId, string $quantity, ?array $lines = null): string
    {
        $this->postJson($this->path('delivery-notes'), [
            'customerId' => $customerId,
            'establishmentId' => null,
            'deliveryDate' => null,
            'deliveryAddressLine1' => null,
            'deliveryAddressLine2' => null,
            'deliveryPostalCode' => null,
            'deliveryCity' => null,
            'deliveryCountryCode' => null,
            'customerReference' => null,
            'remarksPrinted' => null,
            'notesInternal' => null,
            'lines' => $lines ?? [['productId' => $this->laptopId, 'quantity' => $quantity]],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    /** @param list<array<string, mixed>>|null $lines */
    private function draftInvoice(string $customerId, string $quantity, ?array $lines = null): string
    {
        $this->postJson($this->path('invoices'), [
            'customerId' => $customerId,
            'establishmentId' => null,
            'supplyDate' => null,
            'paymentTermsDays' => null,
            'customerReference' => null,
            'notesPrinted' => null,
            'notesInternal' => null,
            'discountAmount' => null,
            'documentTaxComponentIds' => null,
            'lines' => $lines ?? [['productId' => $this->laptopId, 'quantity' => $quantity]],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function customer(): string
    {
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $customer = Customer::create($company, 'CLI-0001', self::aTunisianBusiness('Carthage Conseil'), null, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->flush();

        return $customer->getId()->toRfc4122();
    }

    /** @return list<array<string, mixed>> */
    private function levels(): array
    {
        $this->getJson($this->path('stock-levels').'?productId='.$this->laptopId);
        self::assertResponseIsSuccessful();

        return $this->jsonList();
    }

    private function defaultLocationId(): string
    {
        $this->getJson($this->path('stock-locations'));
        self::assertResponseIsSuccessful();

        return $this->stringAt($this->jsonList()[0], 'id');
    }

    private function unitIdOf(string $code): string
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($unit);

        return $unit->getId()->toRfc4122();
    }

    private function unitName(): string
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);

        return $unit->getName();
    }

    private function roleOf(User $user): Uuid
    {
        $membership = $this->em()->getRepository(Membership::class)->findOneBy(['user' => $user->getId()]);
        self::assertNotNull($membership);

        return $membership->getRole()->getId();
    }

    private function path(string $resource, ?string $id = null): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/'.$resource.(null === $id ? '' : '/'.$id);
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): User
    {
        $user = $this->createUser('seller@twes.local', 'password-1234', $this->company, $permissions, 'seller');
        $this->login('seller@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();

        return $user;
    }
}
