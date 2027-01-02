<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Files\Application\Attachments;
use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Application\ManageCustomerGroups;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Expenses\Application\ManageExpenseCategories;
use App\Module\PriceLists\Application\ManagePriceLists;
use App\Module\PriceLists\Application\PriceListInput;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Purchases\Application\ManagePurchaseOrders;
use App\Module\Purchases\Application\PurchaseOrderInput;
use App\Module\Purchases\Application\PurchaseOrderLineInput;
use App\Module\Purchases\Domain\Model\GoodsReceipt;
use App\Module\Purchases\Domain\Model\PurchaseOrder;
use App\Module\Purchases\Domain\ValueObject\PurchaseOrderHeader;
use App\Module\Purchases\Domain\ValueObject\ReceivedGoods;
use App\Module\Quotes\Application\ManageQuotes;
use App\Module\Quotes\Application\QuoteInput;
use App\Module\Quotes\Domain\ValueObject\QuoteHeader;
use App\Module\Recurring\Domain\Model\RecurringInvoice;
use App\Module\RecurringExpenses\Domain\Model\RecurringExpense;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Records\Application\RecordCatalogue;
use App\Records\Application\RecordReference;
use App\Records\Application\RecordUse;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Application\RecordChanged;
use App\Shared\Domain\Model\Schedule;
use App\Shared\Domain\ValueObject\ScheduleUnit;
use App\Shared\Infrastructure\Doctrine\Meeting\DeletedMeanwhile;
use App\Shared\Infrastructure\Doctrine\Meeting\MergedMeanwhile;
use App\Tenancy\Domain\Model\Company;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;

/**
 * A column naming another module's record by its id alone has no foreign key to make its write wait for a merge or a
 * delete, or to fail it: a price list saved on a customer merged meanwhile would price for nobody. What another request
 * committed after this one read the record is written here beside what this one holds in memory, which reads the same.
 */
final class NamedRecordsHeldTest extends ApiTestCase
{
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private Company $company;
    private Customer $customer;
    private Product $product;
    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        [$this->customer, $this->product, $this->vendor] = [$this->aCustomer('CLI-0001'), $this->aProduct('ART-001'), $this->aVendor('F-001')];
        $this->em()->flush();
    }

    /** @return iterable<string, array{string}> */
    public static function mergedMeanwhile(): iterable
    {
        yield 'the customer a price list is for' => ['customer'];
        yield 'the vendor an order is placed with' => ['vendor'];
        yield 'the product an order line asks for' => ['product'];
    }

    #[DataProvider('mergedMeanwhile')]
    public function testARecordMergedSinceItWasReadIsNotNamedByItsIdAlone(string $subject): void
    {
        [$gone, $kept] = match ($subject) {
            'customer' => [$this->customer, $this->aCustomer('CLI-0002')],
            'vendor' => [$this->vendor, $this->aVendor('F-002')],
            default => [$this->product, $this->aProduct('ART-002')],
        };
        $this->em()->flush();
        $this->em()->getConnection()->executeStatement("UPDATE $subject SET merged_into_id = ?, is_active = false WHERE id = ?", [$kept->getId()->toRfc4122(), $gone->getId()->toRfc4122()]);

        $this->expectException(MergedMeanwhile::class);
        'customer' === $subject ? $this->aPriceList(customer: $gone->getId()) : $this->anOrder();
    }

    /** @return iterable<string, array{string}> */
    public static function deletedMeanwhile(): iterable
    {
        yield 'the group a price list is for' => ['customer_group'];
        yield 'the category a vendor\'s expenses are filed under' => ['expense_category'];
        yield 'the draft quote a file is attached to' => ['quote'];
    }

    #[DataProvider('deletedMeanwhile')]
    public function testARecordDeletedSinceItWasReadIsNotNamedByItsIdAlone(string $subject): void
    {
        $id = match ($subject) {
            'customer_group' => static::getContainer()->get(ManageCustomerGroups::class)->create($this->company, 'Artisans', null, null)->getId(),
            'expense_category' => static::getContainer()->get(ManageExpenseCategories::class)->create($this->company, 'Outillage', null, true, null)->getId(),
            default => static::getContainer()->get(ManageQuotes::class)->create($this->company, new QuoteInput($this->customer->getId(), null, new QuoteHeader(), []), null)->getId(),
        };
        $this->em()->getConnection()->executeStatement("DELETE FROM $subject WHERE id = ?", [$id->toRfc4122()]);

        if ('expense_category' === $subject) {
            $this->aVendor('F-003', $id);
        }

        $this->expectException(DeletedMeanwhile::class);
        match ($subject) {
            'customer_group' => $this->aPriceList(group: $id),
            'expense_category' => self::inATransaction(fn () => $this->em()->flush()),
            default => self::inATransaction(function () use ($id): void {
                static::getContainer()->get(Attachments::class)->attach($this->company, 'quote', $id, 'plan.png', (string) base64_decode(self::PNG, true), null);
            }),
        };
    }

    /** @return iterable<string, array{string}> */
    public static function namedWhileItMayStillGo(): iterable
    {
        yield 'the draft a recurring invoice copies' => ['invoice'];
        yield 'the draft a recurring expense copies' => ['expense'];
        yield 'the place a receipt put goods whose stock is not kept' => ['stock_location'];
    }

    /** Nothing else fails such a write: a schedule would draft from nothing, a receipt say a place nobody finds. */
    #[DataProvider('namedWhileItMayStillGo')]
    public function testADraftOrAPlaceDeletedMeanwhileIsNotNamedByItsIdAlone(string $subject): void
    {
        $gone = Uuid::v7();
        [$week, $today, $now] = [new Schedule(ScheduleUnit::Week, 1), self::dayAsDate($this->company), self::heldNow()];
        if ('stock_location' === $subject) {
            $order = $this->em()->find(PurchaseOrder::class, $this->anOrder()) ?? self::fail('the order vanished');
            $line = $order->getLines()[0];
            $naming = new GoodsReceipt($order, $today, null, [[$line, new ReceivedGoods($line->getId(), $gone, '1')]], null, $now);
        } else {
            $naming = 'invoice' === $subject
                ? new RecurringInvoice($this->company, $gone, $week, $today, null, $today, $now)
                : new RecurringExpense($this->company, $gone, $week, $today, null, false, $today, $now);
        }
        $this->em()->persist($naming);

        $this->expectException(DeletedMeanwhile::class);
        self::inATransaction(fn () => $this->em()->flush());
    }

    /** A draft keeps what it names: only its sending refuses a product merged away, which its reader is told of then. */
    public function testADraftNamingAProductMergedAwayBeforeItWasReadIsStillSaved(): void
    {
        $order = $this->anOrder();
        $kept = $this->aProduct('ART-002');
        $this->em()->flush();
        $this->em()->getConnection()->executeStatement('UPDATE product SET merged_into_id = ?, is_active = false WHERE id = ?', [$kept->getId()->toRfc4122(), $this->product->getId()->toRfc4122()]);
        $this->em()->clear();
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company vanished');

        $revised = static::getContainer()->get(ManagePurchaseOrders::class)->revise($company, $order, new PurchaseOrderInput($this->vendor->getId(), null, new PurchaseOrderHeader(), [new PurchaseOrderLineInput($this->product->getId(), '3'), new PurchaseOrderLineInput($this->product->getId(), '4')]), true, null);

        self::assertCount(2, $revised->getLines());
    }

    /** @return iterable<string, array{SettingLevel, string, mixed}> */
    public static function levelsOfARecord(): iterable
    {
        yield 'customer group' => [SettingLevel::CustomerGroup, 'credit.limit', '900'];
        yield 'customer' => [SettingLevel::Customer, 'credit.limit', '900'];
        yield 'product category' => [SettingLevel::ProductCategory, 'article.stock_tracking', true];
        yield 'product' => [SettingLevel::Product, 'article.stock_tracking', true];
        yield 'establishment' => [SettingLevel::Establishment, 'customer_screen.show_stock', true];
    }

    /** A setting names its record by a path nothing guards: its module holds the record, and says when it went. */
    #[DataProvider('levelsOfARecord')]
    public function testASettingIsNotKeptAtARecordThatWent(SettingLevel $level, string $key, mixed $value): void
    {
        $gone = Uuid::v7();
        $context = new SettingContext(
            $this->company,
            establishmentId: SettingLevel::Establishment === $level ? $gone : null,
            customerGroupId: SettingLevel::CustomerGroup === $level ? $gone : null,
            customerId: SettingLevel::Customer === $level ? $gone : null,
            productCategoryId: SettingLevel::ProductCategory === $level ? $gone : null,
            productId: SettingLevel::Product === $level ? $gone : null,
        );

        $this->expectException(RecordChanged::class);
        static::getContainer()->get(ChangeSettings::class)->change($context, $key, $level, $value, null);
    }

    public function testEveryRecordASettingIsKeptAtIsAmongThoseHeld(): void
    {
        $kept = array_filter(static::getContainer()->get(RecordCatalogue::class)->references(), static fn (RecordReference $reference): bool => 'setting' === $reference->table && RecordUse::Ignored !== $reference->onDelete);

        self::assertEqualsCanonicalizing(
            \array_map(static fn (RecordReference $reference): ?string => $reference->subject, array_values($kept)),
            \array_map(static fn (array $level): string => $level[0]->value, array_values([...self::levelsOfARecord()])),
        );
    }

    private function aCustomer(string $number): Customer
    {
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard') ?? self::fail('no standard regime');
        $customer = Customer::create($this->company, $number, self::aTunisianBusiness('Carthage Conseil'), null, $regime, [], self::heldNow());
        $this->em()->persist($customer);

        return $customer;
    }

    private function aProduct(string $reference): Product
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId()) ?? self::fail('no unit');
        $product = Product::create($this->company, $reference, new ProductDetails('Perceuse', null, ProductKind::Goods, '120'), $unit, null, [], self::heldNow());
        $this->em()->persist($product);

        return $product;
    }

    private function aVendor(string $number, ?Uuid $category = null): Vendor
    {
        $vendor = Vendor::create($this->company, $number, new VendorProfile('Sotumag', defaultExpenseCategoryId: $category), self::heldNow());
        $this->em()->persist($vendor);

        return $vendor;
    }

    private function aPriceList(?Uuid $group = null, ?Uuid $customer = null): void
    {
        static::getContainer()->get(ManagePriceLists::class)->create($this->company, new PriceListInput('Tarif', $group, $customer, null, null, true, []), null);
    }

    private function anOrder(): Uuid
    {
        return static::getContainer()->get(ManagePurchaseOrders::class)->create($this->company, new PurchaseOrderInput($this->vendor->getId(), null, new PurchaseOrderHeader(), [new PurchaseOrderLineInput($this->product->getId(), '3')]), true, null)->getId();
    }
}
