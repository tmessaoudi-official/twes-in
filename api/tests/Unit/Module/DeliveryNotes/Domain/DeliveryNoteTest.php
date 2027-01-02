<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\DeliveryNotes\Domain;

use App\Files\Domain\Model\StoredFile;
use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Model\CustomerTaxRegime;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Model\Unit;
use App\Fiscal\Domain\ValueObject\PrintedNames;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\DeliveryNotes\Domain\Event\DeliveryNoteCancelled;
use App\Module\DeliveryNotes\Domain\Event\DeliveryNoteValidated;
use App\Module\DeliveryNotes\Domain\Exception\DeliveryNoteNotDraft;
use App\Module\DeliveryNotes\Domain\Exception\DeliveryNoteTransitionRefused;
use App\Module\DeliveryNotes\Domain\Exception\InvalidDeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNoteLineTax;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveredQuantity;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteHeader;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteLineDetails;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNotePrint;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteStatus;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Shared\Domain\Model\PostalAddress;
use App\Shared\Domain\ValueObject\PrintSettings;
use App\Shared\Domain\ValueObject\Receiver;
use App\Shared\Domain\ValueObject\ReceiverRule;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tests\Support\InMemoryEstablishments;
use App\Tests\Support\InMemoryNumberingSeries;
use App\Tests\Support\InMemoryTaxComponents;
use App\Tests\Support\InMemoryUnits;
use App\Tests\Support\KeptNames;
use App\Tests\Support\ShippedFiscalPresets;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class DeliveryNoteTest extends TestCase
{
    private \DateTimeImmutable $now;
    private InMemoryUnits $units;
    private InMemoryTaxComponents $taxes;
    private InMemoryEstablishments $establishments;
    private ProvisionCompany $provision;
    private Company $company;
    private Company $globex;
    private Customer $customer;

    protected function setUp(): void
    {
        $clock = new MockClock('2026-09-15 09:00:00');
        $this->now = $clock->now();
        $this->units = new InMemoryUnits();
        $this->taxes = new InMemoryTaxComponents();
        $this->establishments = new InMemoryEstablishments();
        $provision = $this->provision = new ProvisionCompany(ShippedFiscalPresets::presets(), $this->taxes, $this->units, $this->establishments, new InMemoryNumberingSeries(), ShippedFiscalPresets::scales(), $clock);
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->globex = new Company('Globex', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $provision->handle($this->company);
        $provision->handle($this->globex);
        $this->customer = $this->customer($this->company);
    }

    public function testADraftHoldsItsLinesInOrderWithTheRatesItsTaxesHaveToday(): void
    {
        $product = $this->product($this->company);

        $note = DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(customerReference: 'PO-77'), [
            new DeliveryNoteLineDetails($product, 'Portable 14"', '3', $this->unit('C62'), '1250.5', [$this->tax('FODEC'), $this->tax('TVA19')]),
            new DeliveryNoteLineDetails(null, 'Installation', '1.5', $this->unit('HUR'), '80', []),
        ], $this->now);

        self::assertSame(DeliveryNoteStatus::Draft, $note->getStatus());
        self::assertNull($note->getNumber());
        self::assertSame('PO-77', $note->getHeader()->customerReference);
        [$first, $second] = $note->getLines();
        self::assertSame([1, $product, 'Portable 14"', '3.000', 'C62', '1250.5000'], [$first->getPosition(), $first->getProduct(), $first->getDescription(), $first->getQuantity(), $first->getUnit()->getCode(), $first->getUnitPriceNet()]);
        self::assertSame(
            [['FODEC', '1.000', true], ['TVA19', '19.000', false]],
            \array_map(static fn (DeliveryNoteLineTax $tax): array => [$tax->getCode(), $tax->getRate(), $tax->entersVatBase()], $first->getTaxes()),
        );
        self::assertSame([2, null, '1.500', 'HUR', '80.0000', []], [$second->getPosition(), $second->getProduct(), $second->getQuantity(), $second->getUnit()->getCode(), $second->getUnitPriceNet(), $second->getTaxes()]);
    }

    public function testValidatingFreezesTheSellerAsTheNotePrintsIt(): void
    {
        $this->company->reviseProfile(new \App\Tenancy\Domain\ValueObject\CompanyProfile(legalName: 'Acme SARL', addressLine1: '10 rue de Marseille', city: 'Tunis'), new \DateTimeImmutable());
        $note = DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), [
            new DeliveryNoteLineDetails(null, 'Pose', '1', $this->unit('C62'), '40', []),
        ], $this->now);
        self::assertNull($note->getSellerSnapshot(), 'a draft prints the seller as it is today');

        $note->validate('BL-2026-00001', new \DateTimeImmutable('2026-09-15'), new DeliveryNotePrint('fr', true, true, new PrintSettings('', 'auto', 'auto')), KeptNames::of($note), $this->now);
        $this->company->reviseProfile(new \App\Tenancy\Domain\ValueObject\CompanyProfile(legalName: 'Acme Holding SA', addressLine1: '1 avenue de France', city: 'Sousse'), new \DateTimeImmutable());

        self::assertSame(['Acme SARL', 'Tunis'], [$note->getSellerSnapshot()?->name, $note->getSellerSnapshot()?->address->city]);
    }

    public function testANoteIsValidatedOnlyWithANameForEachOfItsUnitsAndARefusalLeavesTheDraftAsItWas(): void
    {
        $note = DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), [
            new DeliveryNoteLineDetails(null, 'Pose', '1', $this->unit('C62'), '40', []),
        ], $this->now);

        try {
            $note->validate('BL-2026-00001', $this->now, new DeliveryNotePrint('fr', true, true, new PrintSettings('', 'auto', 'auto')), PrintedNames::in('fr', [], []), $this->now);
            self::fail('a note whose kept names miss a unit is not validated');
        } catch (\LogicException $refused) {
            self::assertStringContainsString('keeps no name for its unit', $refused->getMessage());
        }
        self::assertSame([DeliveryNoteStatus::Draft, null, null, null, null], [$note->getStatus(), $note->getNumber(), $note->getCustomerSnapshot(), $note->getPrintSettings(), $note->getPrintedNames()]);
    }

    public function testAQuantityIsPositiveAndNoFinerThanItsUnitCounts(): void
    {
        foreach (['0', '-1', '1.5', 'three', '1,0'] as $quantity) {
            $this->assertRefused('quantity', fn () => new DeliveryNoteLineDetails(null, 'Pièce', $quantity, $this->unit('C62'), '10', []), $quantity);
        }
        $this->assertRefused('quantity', fn () => new DeliveryNoteLineDetails(null, 'Pose', '1.255', $this->unit('HUR'), '10', []));

        self::assertSame('1.250', new DeliveryNoteLineDetails(null, 'Pose', '1.25', $this->unit('HUR'), '10', [])->quantity);
        self::assertSame('0.125', new DeliveryNoteLineDetails(null, 'Câble', '0.125', $this->unit('MTR'), '10', [])->quantity);
    }

    public function testAPriceIsNeverNegativeAndCarriesAtMostFourDecimals(): void
    {
        foreach (['-1', '1.23456', '', '12,5'] as $price) {
            $this->assertRefused('unitPriceNet', fn () => new DeliveryNoteLineDetails(null, 'Pièce', '1', $this->unit('C62'), $price, []), $price);
        }

        self::assertSame('0.0000', new DeliveryNoteLineDetails(null, 'Échantillon', '1', $this->unit('C62'), '0', [])->unitPriceNet);
    }

    public function testALineSaysWhatItIs(): void
    {
        $this->assertRefused('description', fn () => new DeliveryNoteLineDetails(null, '  ', '1', $this->unit('C62'), '1', []));
        $this->assertRefused('description', fn () => new DeliveryNoteLineDetails(null, str_repeat('a', DeliveryNoteLineDetails::DESCRIPTION_MAX + 1), '1', $this->unit('C62'), '1', []));
    }

    public function testALineNamesTheLotOrSerialHandedOverOnlyForAProductTrackedByOne(): void
    {
        // docs/SPEC.md § 7, 2026-09-24 12:40 row 5: a line carries the lot or serial actually handed over.
        $lotted = $this->product($this->company);
        $lotted->track(ProductTracking::Lot, $this->now);
        $untracked = Product::create($this->company, 'ART-002', new ProductDetails('Souris', null, ProductKind::Goods, '40'), $this->unit('C62'), null, [], $this->now);

        self::assertSame('L-2409', new DeliveryNoteLineDetails($lotted, 'Colle', '2', $this->unit('C62'), '10', [], ' L-2409 ')->lotCode);
        self::assertNull(new DeliveryNoteLineDetails($lotted, 'Colle', '2', $this->unit('C62'), '10', [], '  ')->lotCode, 'a blank lot names none');
        self::assertNull(new DeliveryNoteLineDetails($lotted, 'Colle', '2', $this->unit('C62'), '10', [])->lotCode);
        $this->assertRefused('lotCode', fn () => new DeliveryNoteLineDetails($untracked, 'Souris', '1', $this->unit('C62'), '40', [], 'L-1'), 'a product not tracked by lot');
        $this->assertRefused('lotCode', fn () => new DeliveryNoteLineDetails(null, 'Pose', '1', $this->unit('C62'), '40', [], 'L-1'), 'a line with no product');
        $this->assertRefused('lotCode', fn () => new DeliveryNoteLineDetails($lotted, 'Colle', '1', $this->unit('C62'), '10', [], 'L 24'), 'a space no label carries');
        $this->assertRefused('lotCode', fn () => new DeliveryNoteLineDetails($lotted, 'Colle', '1', $this->unit('C62'), '10', [], str_repeat('A', DeliveryNoteLineDetails::LOT_CODE_MAX + 1)));

        $note = DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), [
            new DeliveryNoteLineDetails($lotted, 'Colle', '2', $this->unit('C62'), '10', [], 'L-2409'),
            new DeliveryNoteLineDetails($lotted, 'Colle', '1', $this->unit('C62'), '10', []),
        ], $this->now);
        self::assertSame(['L-2409', null], \array_map(static fn ($line): ?string => $line->getLotCode(), $note->getLines()));
        self::assertSame(['lines'], $note->revise($this->establishment(), $this->customer, new DeliveryNoteHeader(), [
            new DeliveryNoteLineDetails($lotted, 'Colle', '2', $this->unit('C62'), '10', [], 'L-2410'),
            new DeliveryNoteLineDetails($lotted, 'Colle', '1', $this->unit('C62'), '10', []),
        ], $this->now), 'another lot is another line');
        $note->validate('BL-2026-00001', new \DateTimeImmutable('2026-09-15'), new DeliveryNotePrint('fr', true, true, new PrintSettings('', 'auto', 'auto')), KeptNames::of($note), $this->now);
        $validated = $note->releaseEvents()[0];
        self::assertInstanceOf(DeliveryNoteValidated::class, $validated);
        self::assertEquals([
            new DeliveredQuantity($lotted->getId(), '2.000', $this->unit('C62')->getId(), 'L-2410'),
            new DeliveredQuantity($lotted->getId(), '1.000', $this->unit('C62')->getId()),
        ], $validated->lines);
    }

    public function testASerialNumberIsNamedOnceOnANote(): void
    {
        // A serial is one piece: named on two lines, it would be handed over twice and found missing only at validation.
        $serialled = $this->product($this->company);
        $serialled->track(ProductTracking::Serial, $this->now);
        $lotted = Product::create($this->company, 'ART-002', new ProductDetails('Colle', null, ProductKind::Goods, '5'), $this->unit('C62'), null, [], $this->now);
        $lotted->track(ProductTracking::Lot, $this->now);
        $line = fn (Product $product, ?string $code): DeliveryNoteLineDetails => new DeliveryNoteLineDetails($product, 'Pièce', '1', $this->unit('C62'), '10', [], $code);
        $create = fn (DeliveryNoteLineDetails ...$lines): DeliveryNote => DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), array_values($lines), $this->now);

        $this->assertRefusedFor('lines[1].lotCode', 'serial_named_once', static fn () => $create($line($serialled, 'SN-1'), $line($serialled, 'SN-1')));
        $note = $create($line($serialled, 'SN-1'), $line($serialled, 'SN-2'), $line($lotted, 'L-1'), $line($lotted, 'L-1'), $line($serialled, null), $line($serialled, null));
        self::assertCount(6, $note->getLines(), 'two serials, a lot on two lines and lines naming none are kept');
        $this->assertRefusedFor('lines[1].lotCode', 'serial_named_once', fn () => $note->revise($this->establishment(), $this->customer, new DeliveryNoteHeader(), [$line($serialled, 'SN-2'), $line($serialled, 'SN-2')], $this->now)); // a revision too
    }

    public function testALineCarriesEachOfItsLineTaxesOnce(): void
    {
        $this->assertRefused('taxComponentIds', fn () => new DeliveryNoteLineDetails(null, 'Pièce', '1', $this->unit('C62'), '1', [$this->tax('TIMBRE')]), 'a stamp is charged on the document');
        $this->assertRefused('taxComponentIds', fn () => new DeliveryNoteLineDetails(null, 'Pièce', '1', $this->unit('C62'), '1', [$this->tax('RS1')]), 'a withholding is charged on the document');
        $this->assertRefused('taxComponentIds', fn () => new DeliveryNoteLineDetails(null, 'Pièce', '1', $this->unit('C62'), '1', [$this->tax('TVA19'), $this->tax('TVA19')]));
    }

    public function testAHeaderKeepsItsTextsWithinBounds(): void
    {
        $this->assertRefused('customerReference', static fn () => new DeliveryNoteHeader(customerReference: str_repeat('a', DeliveryNoteHeader::REFERENCE_MAX + 1)));
        $this->assertRefused('remarksPrinted', static fn () => new DeliveryNoteHeader(remarksPrinted: str_repeat('a', DeliveryNoteHeader::TEXT_MAX + 1)));
        $this->assertRefused('notesInternal', static fn () => new DeliveryNoteHeader(notesInternal: str_repeat('a', DeliveryNoteHeader::TEXT_MAX + 1)));

        $header = new DeliveryNoteHeader(customerReference: '  ', remarksPrinted: '', notesInternal: ' Fragile ');
        self::assertSame([null, null, 'Fragile'], [$header->customerReference, $header->remarksPrinted, $header->notesInternal]);
    }

    public function testEverythingANoteNamesBelongsToItsCompany(): void
    {
        $theirs = $this->establishments->ofCompany($this->globex->getId())[0];
        $this->assertRefused('establishmentId', fn () => DeliveryNote::create($this->company, $theirs, $this->customer, new DeliveryNoteHeader(), [], $this->now));
        $this->assertRefused('customerId', fn () => DeliveryNote::create($this->company, $this->establishment(), $this->customer($this->globex), new DeliveryNoteHeader(), [], $this->now));
        $this->assertRefused('lines[0].productId', fn () => DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), [
            new DeliveryNoteLineDetails($this->product($this->globex), 'Portable', '1', $this->unit('C62'), '1', []),
        ], $this->now));
        $this->assertRefused('lines[1].unitId', fn () => DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), [
            new DeliveryNoteLineDetails(null, 'Pièce', '1', $this->unit('C62'), '1', []),
            new DeliveryNoteLineDetails(null, 'Pièce', '1', $this->unit('C62', $this->globex), '1', []),
        ], $this->now));
        $this->assertRefused('lines[0].taxComponentIds', fn () => DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), [
            new DeliveryNoteLineDetails(null, 'Pièce', '1', $this->unit('C62'), '1', [$this->tax('TVA19', $this->globex)]),
        ], $this->now));
    }

    public function testARevisionNamesTheFieldsItChangedAndLeavesAnIdenticalNoteAlone(): void
    {
        $lines = [new DeliveryNoteLineDetails(null, 'Pièce', '2', $this->unit('C62'), '10', [$this->tax('TVA19')])];
        $note = DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), $lines, $this->now);
        $later = $this->now->modify('+1 hour');

        self::assertSame([], $note->revise($this->establishment(), $this->customer, new DeliveryNoteHeader(), [new DeliveryNoteLineDetails(null, 'Pièce', '2.000', $this->unit('C62'), '10.0000', [$this->tax('TVA19')])], $later));
        self::assertEquals($this->now, $note->getUpdatedAt());
        $firstLine = $note->getLines()[0];

        $other = $this->customer($this->company, 'CLI-0002');
        $changed = $note->revise($this->establishment(), $other, new DeliveryNoteHeader(new \DateTimeImmutable('2026-09-20'), new PostalAddress('Rue de Marseille', null, '1000', 'Tunis', 'TN'), 'PO-78'), [
            new DeliveryNoteLineDetails(null, 'Pièce', '3', $this->unit('C62'), '10', [$this->tax('TVA19')]),
        ], $later);

        self::assertSame(['customerId', 'deliveryDate', 'deliveryAddress', 'customerReference', 'lines'], $changed);
        self::assertEquals($later, $note->getUpdatedAt());
        self::assertSame('3.000', $note->getLines()[0]->getQuantity());
        self::assertNotSame($firstLine, $note->getLines()[0], 'changed lines are written again');
        self::assertSame('2026-09-20', $note->getHeader()->deliveryDate?->format('Y-m-d'));
    }

    public function testValidationNumbersTheNoteAndFreezesWhatItsCustomerAndItsTaxesWereThatDay(): void
    {
        $billing = new PostalAddress('Rue de Rome', null, '1000', 'Tunis', 'TN');
        $customer = Customer::create($this->company, 'CLI-0009', new CustomerProfile(CustomerKind::Company, 'Carthage Conseil', 'Carthage Conseil SARL', ['matricule_fiscal' => '1234567APM000'], billingAddress: $billing), null, new CustomerTaxRegime('TN', 'standard', 'fiscal.regime.standard', [], 'fiscal.mention.standard', 0, $this->now), [], $this->now);
        $product = $this->product($this->company);
        $note = DeliveryNote::create($this->company, $this->establishment(), $customer, new DeliveryNoteHeader(), [
            new DeliveryNoteLineDetails($product, 'Portable', '2', $this->unit('C62'), '10', [$this->tax('TVA19')]),
            new DeliveryNoteLineDetails(null, 'Pose', '1.5', $this->unit('HUR'), '40', []),
        ], $this->now);
        $vat = $this->tax('TVA19');
        $vat->revise($vat->getName(), '18', null, null, false, $vat->isDefault(), true, $vat->getExemptionMention(), $vat->getSortOrder(), 3, $this->now);
        $later = $this->now->modify('+1 hour');

        $note->validate('BL-2026-00001', new \DateTimeImmutable('2026-09-15 00:00:00', new \DateTimeZone('UTC')), new DeliveryNotePrint('fr', true, true, new PrintSettings('', 'auto', 'auto')), KeptNames::of($note), $later);

        self::assertSame([DeliveryNoteStatus::Validated, 'BL-2026-00001', '2026-09-15'], [$note->getStatus(), $note->getNumber(), $note->getIssueDate()?->format('Y-m-d')]);
        self::assertEquals($later, $note->getUpdatedAt());
        self::assertSame('18.000', $note->getLines()[0]->getTaxes()[0]->getRate(), 'a validated note carries the rates of its issue day');
        self::assertSame($billing->parts(), $note->getHeader()->deliveryAddress->parts(), 'goods go to the billing address when neither the note nor the customer names another');
        $customer->revise('CLI-0010', new CustomerProfile(CustomerKind::Individual, 'Renamed'), null, $customer->getTaxRegime(), [], true, $later);
        $snapshot = $note->getCustomerSnapshot();
        self::assertNotNull($snapshot);
        self::assertSame(
            ['CLI-0009', 'company', 'Carthage Conseil', 'Carthage Conseil SARL', ['matricule_fiscal' => '1234567APM000'], $billing->parts(), 'standard', 'fiscal.mention.standard'],
            [$snapshot->number, $snapshot->kind, $snapshot->name, $snapshot->legalName, $snapshot->identifiers, $snapshot->billingAddress->parts(), $snapshot->taxRegimeCode, $snapshot->taxMentionKey],
            'what the customer was called the day the note was validated',
        );

        $events = $note->releaseEvents();
        self::assertCount(1, $events);
        $validated = $events[0];
        self::assertInstanceOf(DeliveryNoteValidated::class, $validated);
        self::assertSame(
            [$note->getId(), $this->company->getId(), $this->establishment()->getId(), 'BL-2026-00001', '2026-09-15'],
            [$validated->deliveryNoteId, $validated->companyId, $validated->establishmentId, $validated->number, $validated->issueDate->format('Y-m-d')],
        );
        self::assertEquals([
            new DeliveredQuantity($product->getId(), '2.000', $this->unit('C62')->getId()),
            new DeliveredQuantity(null, '1.500', $this->unit('HUR')->getId()),
        ], $validated->lines);
        self::assertSame([], $note->releaseEvents(), 'an event is released once');

        $this->expectException(DeliveryNoteNotDraft::class);
        $note->validate('BL-2026-00002', new \DateTimeImmutable('2026-09-15'), new DeliveryNotePrint('fr', true, true, new PrintSettings('', 'auto', 'auto')), KeptNames::of($note), $later);
    }

    public function testValidationRefusesAQuantityItsUnitNoLongerCounts(): void
    {
        $kilogram = Unit::create($this->company, 'KGM', 'Kilogramme', 3, 9, $this->now);
        $note = DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), [
            new DeliveryNoteLineDetails(null, 'Farine', '2.5', $kilogram, '1', []),
        ], $this->now);
        $kilogram->revise('Kilogramme', 0, true, 9, $this->now);

        $this->assertRefused('quantity', fn () => $note->validate('BL-2026-00001', new \DateTimeImmutable('2026-09-15'), new DeliveryNotePrint('fr', true, true, new PrintSettings('', 'auto', 'auto')), KeptNames::of($note), $this->now));
        self::assertSame([DeliveryNoteStatus::Draft, null, []], [$note->getStatus(), $note->getNumber(), $note->releaseEvents()]);

        $kilogram->revise('Kilogramme', 1, true, 9, $this->now);
        $note->validate('BL-2026-00001', new \DateTimeImmutable('2026-09-15'), new DeliveryNotePrint('fr', true, true, new PrintSettings('', 'auto', 'auto')), KeptNames::of($note), $this->now);
        self::assertSame(DeliveryNoteStatus::Validated, $note->getStatus());
    }

    public function testANoteIsValidatedWithALineAndGoesWhereItOrItsCustomerSays(): void
    {
        $empty = DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), [], $this->now);
        $this->assertRefused('lines', fn () => $empty->validate('BL-2026-00001', new \DateTimeImmutable('2026-09-15'), new DeliveryNotePrint('fr', true, true, new PrintSettings('', 'auto', 'auto')), KeptNames::of($empty), $this->now));
        self::assertSame([DeliveryNoteStatus::Draft, null, null, []], [$empty->getStatus(), $empty->getNumber(), $empty->getCustomerSnapshot(), $empty->releaseEvents()]);

        $shipping = new PostalAddress('Zone industrielle', null, '3000', 'Sfax', 'TN');
        $customer = Customer::create($this->company, 'CLI-0002', new CustomerProfile(CustomerKind::Company, 'Sfax Négoce', billingAddress: new PostalAddress('Avenue Bourguiba', null, '1000', 'Tunis', 'TN'), shippingAddress: $shipping), null, new CustomerTaxRegime('TN', 'standard', 'fiscal.regime.standard', [], null, 0, $this->now), [], $this->now);
        $toTheWarehouse = $this->validated($customer, new DeliveryNoteHeader());
        self::assertSame($shipping->parts(), $toTheWarehouse->getHeader()->deliveryAddress->parts());

        $site = new PostalAddress('Chantier Lac 2', null, '1053', 'Tunis', 'TN');
        self::assertSame($site->parts(), $this->validated($customer, new DeliveryNoteHeader(deliveryAddress: $site))->getHeader()->deliveryAddress->parts());
    }

    /**
     * The delivery is a moment, kept to the second in UTC: its day is the company's, so half past midnight in Tunis is
     * the issue day although it is still the day before in UTC, and nothing is delivered after now.
     */
    public function testAValidatedNoteIsDeliveredAtAMomentFromItsIssueDayToNowAndNeverAgain(): void
    {
        $note = $this->validated($this->customer, new DeliveryNoteHeader(new \DateTimeImmutable('2026-09-30')));
        self::assertNull($note->getDeliveredAt(), 'the day a validated note expects is not a delivery');
        $later = $this->now->modify('+1 day');
        $this->assertRefused('deliveredAt', static fn () => $note->deliver(new \DateTimeImmutable('2026-09-14 22:30:00 UTC'), $later, ReceiverRule::Optional), 'before the issue day, in the company\'s zone');
        $this->assertRefused('deliveredAt', static fn () => $note->deliver($later->modify('+1 second'), $later, ReceiverRule::Optional), 'after now');
        self::assertSame(DeliveryNoteStatus::Validated, $note->getStatus());

        $note->deliver(new \DateTimeImmutable('2026-09-14 23:30:07 UTC'), $later, ReceiverRule::Optional);

        self::assertSame(
            [DeliveryNoteStatus::Delivered, '2026-09-14 23:30:07 UTC', '2026-09-15'],
            [$note->getStatus(), $note->getDeliveredAt()?->format('Y-m-d H:i:s T'), $note->getHeader()->deliveryDate?->format('Y-m-d')],
        );
        self::assertEquals($later, $note->getUpdatedAt());
        self::assertSame([], $note->releaseEvents(), 'the stock left with validation');
        $draft = DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), [], $this->now);
        $number = ['reference' => $note->getNumber() ?? self::fail('a validated note is numbered')];
        $abandoned = DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), [], $this->now);
        $abandoned->cancel($this->now);
        $cancelled = $this->validated($this->customer, new DeliveryNoteHeader());
        $cancelled->cancel($later);
        $invoiced = $this->validated($this->customer, new DeliveryNoteHeader());
        $invoiced->markInvoiced(Uuid::v7(), $later);
        $invoicedNumber = ['reference' => $invoiced->getNumber() ?? self::fail('a validated note is numbered')];
        $cancelledNumber = ['reference' => $cancelled->getNumber() ?? self::fail('a validated note is numbered')];
        foreach ([
            'deliver again' => [static fn () => $note->deliver($later, $later, ReceiverRule::Optional), 'note_delivered_already', $number],
            'cancel an invoiced note' => [static fn () => $invoiced->cancel($later), 'note_not_cancellable', $invoicedNumber],
            'deliver a cancelled note' => [static fn () => $cancelled->deliver($later, $later, ReceiverRule::Optional), 'note_not_validated', $cancelledNumber],
            'cancel again' => [static fn () => $cancelled->cancel($later), 'note_cancelled_already', $cancelledNumber],
            'deliver a draft, which has no number to be named by' => [static fn () => $draft->deliver($later, $later, ReceiverRule::Optional), 'note_draft_not_validated', []],
            'invoice a draft' => [static fn () => $draft->markInvoiced(Uuid::v7(), $later), 'note_draft_not_invoiceable', []],
            'deliver an abandoned draft' => [static fn () => $abandoned->deliver($later, $later, ReceiverRule::Optional), 'note_draft_cancelled', []],
            'invoice an abandoned draft' => [static fn () => $abandoned->markInvoiced(Uuid::v7(), $later), 'note_draft_cancelled', []],
            'name the receiver of a draft' => [static fn () => $draft->correctReceiver(Receiver::named('Ahmed Ben Salah'), $later, null), 'receiver_named_as_drafted', []],
        ] as $case => [$attempt, $reason, $params]) {
            try {
                $attempt();
                self::fail("$case accepted");
            } catch (DeliveryNoteTransitionRefused $refused) {
                self::assertSame([$reason, $params], [$refused->reason, $refused->params], $case);
            }
        }
    }

    public function testCancellingKeepsTheNumberAndTellsOnlyWhenTheNoteWasValidated(): void
    {
        $draft = DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), [], $this->now);
        $draft->cancel($this->now);
        self::assertSame([DeliveryNoteStatus::Cancelled, null, []], [$draft->getStatus(), $draft->getNumber(), $draft->releaseEvents()]);
        try {
            $draft->cancel($this->now);
            self::fail('a cancelled note was cancelled again');
        } catch (DeliveryNoteTransitionRefused $refused) {
            self::assertSame(['note_draft_cancelled', []], [$refused->reason, $refused->params], 'an abandoned draft is said as abandoned, never by an id');
        }
        try {
            $draft->validate('BL-2026-00001', new \DateTimeImmutable('2026-09-15'), new DeliveryNotePrint('fr', true, true, new PrintSettings('', 'auto', 'auto')), KeptNames::of($draft), $this->now);
            self::fail('a cancelled note was validated');
        } catch (DeliveryNoteNotDraft $refused) {
            self::assertSame(['note_draft_cancelled', []], [$refused->reason, $refused->params], 'an abandoned draft is said as abandoned, never by an id');
        }

        $note = $this->validated($this->customer, new DeliveryNoteHeader());
        $later = $this->now->modify('+1 hour');
        $note->cancel($later);

        self::assertSame([DeliveryNoteStatus::Cancelled, 'BL-2026-00001'], [$note->getStatus(), $note->getNumber()]);
        self::assertEquals($later, $note->getUpdatedAt());
        self::assertEquals([new DeliveryNoteCancelled($note->getId(), $this->company->getId(), $this->establishment()->getId(), 'BL-2026-00001')], $note->releaseEvents());

        $delivered = $this->validated($this->customer, new DeliveryNoteHeader());
        $delivered->deliver($later, $later, ReceiverRule::Optional);
        $delivered->releaseEvents();
        $delivered->cancel($later);
        self::assertSame(DeliveryNoteStatus::Cancelled, $delivered->getStatus());
        self::assertCount(1, $delivered->releaseEvents(), 'one said delivered by mistake brings its goods back too');
    }

    public function testANumberedNoteKeepsTheOnePdfItWasIssuedWith(): void
    {
        $pdf = fn (Company $company): StoredFile => new StoredFile($company, 'BL-2026-00001.pdf', 'application/pdf', '%PDF-1.7', null, $this->now);
        $draft = DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), [], $this->now);
        $note = $this->validated($this->customer, new DeliveryNoteHeader());
        $issued = $pdf($this->company);

        foreach ([
            'a draft' => [fn () => $draft->attachPdf($pdf($this->company)), 'Only a numbered delivery note keeps the PDF'],
            'another company\'s file' => [fn () => $note->attachPdf($pdf($this->globex)), 'keeps a file of its own company'],
        ] as $case => [$attempt, $said]) {
            try {
                $attempt();
                self::fail("$case was attached");
            } catch (\LogicException $refused) {
                self::assertStringContainsString($said, $refused->getMessage(), $case);
            }
        }

        $note->attachPdf($issued);
        self::assertSame($issued, $note->getPdfFile());
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('already keeps the PDF it was issued with');
        $note->attachPdf($pdf($this->company));
    }

    /**
     * Who received the goods: chosen on the draft, which then prints it, or given at the delivery, which replaces it; the
     * company's rule refuses a delivery without one when it requires one, and any receiver when it is off. Once
     * delivered, a wrong name is corrected, and says what changed.
     */
    public function testTheReceiverIsChosenOnTheDraftGivenAtTheDeliveryAndCorrectedAfterwards(): void
    {
        $sami = Receiver::named('Sami', Uuid::v7());
        $draft = DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), [], $this->now);
        self::assertSame(['receivedBy'], new DeliveryNoteHeader(receivedBy: $sami)->differencesFrom($draft->getHeader()));
        self::assertSame([], new DeliveryNoteHeader(receivedBy: Receiver::named('Sami', $sami->contactId))->differencesFrom(new DeliveryNoteHeader(receivedBy: $sami)));

        $chosen = $this->validated($this->customer, new DeliveryNoteHeader(receivedBy: $sami));
        self::assertEquals($sami, $chosen->getHeader()->receivedBy, 'a validated note keeps the receiver its draft chose, which it prints');
        $chosen->deliver($this->now, $this->now, ReceiverRule::Required, $chosen->getHeader()->receivedBy);
        self::assertEquals($sami, $chosen->getHeader()->receivedBy, 'a delivery given the one chosen keeps it');
        $emptied = $this->validated($this->customer, new DeliveryNoteHeader(receivedBy: $sami));
        $emptied->deliver($this->now, $this->now, ReceiverRule::Optional, null);
        self::assertNull($emptied->getHeader()->receivedBy, 'a delivery naming nobody records nobody, whoever the draft named');

        $required = $this->validated($this->customer, new DeliveryNoteHeader());
        $this->assertRefusedFor('receivedBy', 'receiver_required', fn () => $required->deliver($this->now, $this->now, ReceiverRule::Required));
        self::assertSame(DeliveryNoteStatus::Validated, $required->getStatus());
        $ahmed = Receiver::named('Ahmed');
        $required->deliver($this->now, $this->now, ReceiverRule::Required, $ahmed);
        self::assertEquals($ahmed, $required->getHeader()->receivedBy);

        $off = $this->validated($this->customer, new DeliveryNoteHeader());
        $this->assertRefusedFor('receivedBy', 'receiver_off', fn () => $off->deliver($this->now, $this->now, ReceiverRule::Off, $ahmed));

        $later = $this->now->modify('+1 hour');
        $full = Receiver::named('Ahmed Ben Salah');
        $clerk = Uuid::v7();
        self::assertTrue($required->correctReceiver($full, $later, $clerk));
        self::assertEquals([$full, $later], [$required->getHeader()->receivedBy, $required->getUpdatedAt()]);
        self::assertFalse($required->correctReceiver(Receiver::named('Ahmed Ben Salah'), $later, null), 'the same name changes nothing');
        self::assertTrue($required->correctReceiver(null, $later, null), 'a receiver recorded by mistake is taken away');
        self::assertNull($required->getHeader()->receivedBy);
        self::assertSame([
            ['previous' => 'Ahmed', 'previousContactId' => null, 'correctedAt' => $later->format(\DATE_ATOM), 'correctedBy' => $clerk->toRfc4122()],
            ['previous' => 'Ahmed Ben Salah', 'previousContactId' => null, 'correctedAt' => $later->format(\DATE_ATOM), 'correctedBy' => null],
        ], $required->getReceiverCorrections(), 'every name a correction replaced is kept, with when and by whom; one changing nothing adds none');
        $this->expectException(DeliveryNoteTransitionRefused::class);
        $draft->correctReceiver($full, $later, null);
    }

    public function testTheIssuedPrintNamesWhoReceivedAsTheNoteWasValidatedWhateverIsCorrectedSince(): void
    {
        $ahmed = Receiver::named('Ahmed Ben Salah', Uuid::v7());
        $draft = DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(receivedBy: $ahmed), [], $this->now);
        self::assertNull($draft->getPrintedReceiverName(), 'a draft has printed nothing');

        $chosen = $this->validated($this->customer, new DeliveryNoteHeader(receivedBy: $ahmed));
        self::assertSame('Ahmed Ben Salah', $chosen->getPrintedReceiverName());
        $chosen->correctReceiver(Receiver::named('Sami'), $this->now, null);
        $chosen->deliver($this->now, $this->now, ReceiverRule::Optional, Receiver::named('Mounir'));
        self::assertSame(['Mounir', 'Ahmed Ben Salah'], [$chosen->getHeader()->receivedBy?->name, $chosen->getPrintedReceiverName()]);

        $named = DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(receivedBy: $ahmed), [
            new DeliveryNoteLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', []),
        ], $this->now);
        $named->validate('BL-2026-00002', new \DateTimeImmutable('2026-09-15'), new DeliveryNotePrint('fr', true, true, new PrintSettings('', 'auto', 'auto')), KeptNames::of($named), $this->now, Receiver::named('Sami'));
        self::assertSame(['Sami', 'Sami'], [$named->getHeader()->receivedBy?->name, $named->getPrintedReceiverName()], 'named as it is validated, as « Valider et livrer » does, it prints');

        self::assertNull($this->validated($this->customer, new DeliveryNoteHeader())->getPrintedReceiverName());
    }

    public function testAValidatedOrDeliveredNoteIsInvoicedOnceAndIsThenNeitherDeliveredNorCancelled(): void
    {
        $invoiceId = Uuid::v7();
        $today = new \DateTimeImmutable('2026-09-15 00:00:00', new \DateTimeZone('UTC'));
        $later = $this->now->modify('+1 hour');
        $validated = $this->validated($this->customer, new DeliveryNoteHeader(new \DateTimeImmutable('2026-09-20')));
        $delivered = $this->validated($this->customer, new DeliveryNoteHeader());
        $delivered->deliver($this->now, $this->now, ReceiverRule::Optional);
        $cancelled = $this->validated($this->customer, new DeliveryNoteHeader());
        $cancelled->cancel($this->now);
        $cancelled->releaseEvents();

        $validated->markInvoiced($invoiceId, $later);
        $delivered->markInvoiced($invoiceId, $later);

        foreach ([$validated, $delivered] as $note) {
            self::assertSame(DeliveryNoteStatus::Invoiced, $note->getStatus());
            self::assertTrue($invoiceId->equals($note->getInvoicedByInvoiceId()));
            self::assertEquals($later, $note->getUpdatedAt());
            self::assertSame([], $note->releaseEvents(), 'the invoice tells what it invoiced');
        }
        // Invoiced without being delivered, a note keeps the day it expects and has no delivery to show.
        self::assertSame(['2026-09-20', null], [$validated->getHeader()->deliveryDate?->format('Y-m-d'), $validated->getDeliveredAt()]);
        self::assertEquals($this->now, $delivered->getDeliveredAt());
        self::assertNull($cancelled->getInvoicedByInvoiceId());
        foreach ([
            'invoiced again' => static fn () => $validated->markInvoiced(Uuid::v7(), $later),
            'delivered again once invoiced' => static fn () => $delivered->deliver($later, $later, ReceiverRule::Optional),
            'cancelled once invoiced' => static fn () => $delivered->cancel($later),
            'a draft invoiced' => fn () => DeliveryNote::create($this->company, $this->establishment(), $this->customer, new DeliveryNoteHeader(), [], $this->now)->markInvoiced($invoiceId, $later),
            'a cancelled note invoiced' => static fn () => $cancelled->markInvoiced($invoiceId, $later),
        ] as $case => $attempt) {
            try {
                $attempt();
                self::fail("$case accepted");
            } catch (DeliveryNoteTransitionRefused) {
            }
        }
        self::assertTrue($invoiceId->equals($validated->getInvoicedByInvoiceId()), 'a refused move changes nothing');
        self::assertSame(DeliveryNoteStatus::Cancelled, $cancelled->getStatus());
    }

    /**
     * A note invoiced before its goods left records their delivery afterwards: it stays invoiced, and now says when the
     * goods arrived and who received them. Once recorded, a second delivery is refused as it is on any delivered note.
     */
    public function testANoteInvoicedBeforeItsGoodsLeftRecordsTheirDeliveryAndStaysInvoiced(): void
    {
        $invoiceId = Uuid::v7();
        $later = $this->now->modify('+1 hour');
        $note = $this->validated($this->customer, new DeliveryNoteHeader(new \DateTimeImmutable('2026-09-20')));
        $note->markInvoiced($invoiceId, $later);

        $note->deliver($later, $later, ReceiverRule::Optional, Receiver::named('Samir Ben Ali'));

        self::assertSame(DeliveryNoteStatus::Invoiced, $note->getStatus());
        self::assertTrue($invoiceId->equals($note->getInvoicedByInvoiceId()));
        self::assertEquals($later, $note->getDeliveredAt());
        self::assertSame('Samir Ben Ali', $note->getHeader()->receivedBy?->name);
        try {
            $note->deliver($later, $later, ReceiverRule::Optional);
            self::fail('delivered twice');
        } catch (DeliveryNoteTransitionRefused $refused) {
            self::assertSame('note_delivered_already', $refused->reason);
        }
    }

    /** A day a draft expects reads back as that day wherever the company is, west of Greenwich, where UTC's midnight is still the day before, too. */
    public function testAnExpectedDayReadsBackAsTheSameDayOnTheCompanysClock(): void
    {
        $montreal = new Company('Érable', 'TN', 'TND', 'fr', 'America/Montreal', new \DateTimeImmutable());
        $this->provision->handle($montreal);

        $note = DeliveryNote::create($montreal, $this->establishments->ofCompany($montreal->getId())[0], $this->customer($montreal), new DeliveryNoteHeader(new \DateTimeImmutable('2026-09-30')), [], $this->now);

        self::assertSame('2026-09-30', $note->getHeader()->deliveryDate?->format('Y-m-d'));
    }

    /** A note validated on 2026-09-15 with one line, its validation event already released. */
    private function validated(Customer $customer, DeliveryNoteHeader $header): DeliveryNote
    {
        $note = DeliveryNote::create($this->company, $this->establishment(), $customer, $header, [
            new DeliveryNoteLineDetails(null, 'Pièce', '1', $this->unit('C62'), '10', []),
        ], $this->now);
        $note->validate('BL-2026-00001', new \DateTimeImmutable('2026-09-15'), new DeliveryNotePrint('fr', true, true, new PrintSettings('', 'auto', 'auto')), KeptNames::of($note), $this->now);
        $note->releaseEvents();

        return $note;
    }

    /** @param \Closure(): mixed $attempt */
    private function assertRefusedFor(string $field, string $reason, \Closure $attempt): void
    {
        try {
            $attempt();
            self::fail("$field accepted");
        } catch (InvalidDeliveryNote $refused) {
            self::assertSame([$field, $reason], [$refused->field, $refused->reason]);
        }
    }

    /** @param \Closure(): mixed $attempt */
    private function assertRefused(string $field, \Closure $attempt, string $case = ''): void
    {
        try {
            $attempt();
            self::fail("$field accepted $case");
        } catch (InvalidDeliveryNote $refused) {
            self::assertSame($field, $refused->field, $case);
        }
    }

    private function establishment(): Establishment
    {
        return $this->establishments->ofCompany($this->company->getId())[0];
    }

    private function customer(Company $company, string $number = 'CLI-0001'): Customer
    {
        $regime = new CustomerTaxRegime('TN', 'standard', 'fiscal.regime.standard', [], null, 0, $this->now);

        return Customer::create($company, $number, new CustomerProfile(CustomerKind::Company, 'Carthage Conseil'), null, $regime, [], $this->now);
    }

    private function product(Company $company): Product
    {
        return Product::create($company, 'ART-001', new ProductDetails('Portable 14"', null, ProductKind::Goods, '1250'), $this->unit('C62', $company), null, [], $this->now);
    }

    private function unit(string $code, ?Company $company = null): Unit
    {
        $unit = $this->units->ofCodeInCompany($code, ($company ?? $this->company)->getId());
        self::assertNotNull($unit);

        return $unit;
    }

    private function tax(string $code, ?Company $company = null): TaxComponent
    {
        $tax = $this->taxes->ofCodeInCompany($code, ($company ?? $this->company)->getId());
        self::assertNotNull($tax);

        return $tax;
    }
}
