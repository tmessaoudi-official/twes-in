<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Tenancy\Domain\Model\Company;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;

/**
 * An empty string sent where a day is optional is refused on its field, on every resource alike: null is how no day is
 * said, and reading the empty string as a day would record today, which nobody wrote.
 */
final class EmptyDaysTest extends ApiTestCase
{
    private const string ABSENT = '0192f0c0-0000-7000-8000-000000000000';

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->createUser('writer@twes.local', 'password-1234', $this->company, ['quote.write', 'delivery_note.write', 'expense.write', 'product.write', 'price_list.write', 'purchase_order.write', 'purchase_order.receive', 'stock.write', 'stock.count', 'invoice.read', 'invoice.write', 'payment.write'], 'writer');
        $this->login('writer@twes.local', 'password-1234');
    }

    /** @param array<string, mixed> $body */
    #[TestWith(['price-lists', ['name' => 'Soldes', 'validFrom' => ''], 'validFrom'])]
    #[TestWith(['price-lists', ['name' => 'Soldes', 'validTo' => ''], 'validTo'])]
    #[TestWith(['delivery-notes', ['lines' => [], 'deliveryDate' => ''], 'deliveryDate'])]
    #[TestWith(['invoices', ['lines' => [], 'supplyDate' => ''], 'supplyDate'])]
    #[TestWith(['invoices', ['lines' => [], 'purchaseAttestationNumber' => 'BC-12', 'purchaseAttestationDate' => ''], 'purchaseAttestationDate'])]
    #[TestWith(['invoices/bulk-check', ['action' => 'pay', 'ids' => [self::ABSENT], 'date' => ''], 'date'])]
    #[TestWith(['purchase-orders', ['lines' => [], 'expectedOn' => ''], 'expectedOn'])]
    #[TestWith(['purchase-orders/'.self::ABSENT.'/receipts', ['receivedOn' => '2026-03-02', 'lines' => [['orderLineId' => self::ABSENT, 'locationId' => self::ABSENT, 'quantity' => '1', 'lotCode' => 'L1', 'lotExpiresOn' => '']]], 'lines[0][lotExpiresOn]'])]
    #[TestWith(['quotes/'.self::ABSENT.'/accept', ['answeredOn' => ''], 'answeredOn'])]
    #[TestWith(['quotes/'.self::ABSENT.'/refuse', ['answeredOn' => ''], 'answeredOn'])]
    #[TestWith(['recurring-invoices', ['modelInvoiceId' => self::ABSENT, 'unit' => 'week', 'every' => 1, 'startsOn' => '2026-03-02', 'endsOn' => ''], 'endsOn'])]
    #[TestWith(['recurring-expenses', ['modelExpenseId' => self::ABSENT, 'unit' => 'week', 'every' => 1, 'startsOn' => '2026-03-02', 'endsOn' => ''], 'endsOn'])]
    #[TestWith(['stock-movements', ['productId' => self::ABSENT, 'operation' => 'receive', 'quantity' => '1', 'toLocationId' => self::ABSENT, 'lotCode' => 'L1', 'lotExpiresOn' => ''], 'lotExpiresOn'])]
    #[TestWith(['stock-movements', ['productId' => self::ABSENT, 'operation' => 'receive', 'quantity' => '1', 'toLocationId' => self::ABSENT, 'receivedOn' => ''], 'receivedOn'])]
    #[TestWith(['stock-receipts', ['productId' => self::ABSENT, 'parts' => [['locationId' => self::ABSENT, 'quantity' => '1']], 'lotCode' => 'L1', 'lotExpiresOn' => ''], 'lotExpiresOn'])]
    #[TestWith(['stock-receipts', ['productId' => self::ABSENT, 'parts' => [['locationId' => self::ABSENT, 'quantity' => '1']], 'receivedOn' => ''], 'receivedOn'])]
    #[TestWith(['stock-counts', ['productId' => self::ABSENT, 'parts' => [['locationId' => self::ABSENT, 'quantity' => '1']], 'lotCode' => 'L1', 'lotExpiresOn' => ''], 'lotExpiresOn'])]
    public function testAnEmptyDayIsRefusedOnItsField(string $path, array $body, string $field): void
    {
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/'.$path, $body);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertContains($field, array_column($this->refusals(), 'propertyPath'));
        self::assertSame('not_a_date', $this->refusalOf($field)[0]);
    }

    /** The year the calendar has none of, and the day whose eve falls in it, are no days either: the database holds neither. */
    #[TestWith(['0000-01-01'])]
    #[TestWith(['0001-01-01'])]
    public function testADayBeforeTheCalendarStartsIsRefused(string $day): void
    {
        $this->postJson('/api/companies/'.$this->company->getId()->toRfc4122().'/price-lists', ['name' => 'Soldes', 'validFrom' => $day]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('not_a_date', $this->refusalOf('validFrom')[0]);
    }
}
