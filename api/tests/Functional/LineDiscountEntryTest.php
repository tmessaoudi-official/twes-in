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
use App\Tenancy\Domain\Model\Company;

/**
 * How a person types a line's discount given as an amount is a company's choice: for the whole line, as by default, or
 * for each unit, which the line editor multiplies by the quantity. Only the typing changes: what is stored, worked out
 * and printed stays the whole line's discount, at most its total, so the invoice and quote forms are told the choice
 * and the API takes the same body either way.
 */
final class LineDiscountEntryTest extends ApiTestCase
{
    private const string KEY = 'document.line_discount_amount_entry';

    private Company $company;
    private string $customerId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $customer = Customer::create($this->company, 'CLI-0001', self::aTunisianBusiness('Carthage Conseil'), null, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->flush();
        $this->customerId = $customer->getId()->toRfc4122();
        $this->createUser('owner@twes.local', 'password-1234', $this->company, ['*'], 'owner');
        $this->login('owner@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    public function testTheCompanyTypesItForTheWholeLineUntilItChoosesEachUnit(): void
    {
        $this->getJson($this->companyPath().'/settings?chain=parties');
        self::assertResponseIsSuccessful();
        $row = array_values(array_filter($this->jsonList(), static fn (array $row): bool => self::KEY === $row['key']))[0] ?? null;
        self::assertNotNull($row, 'the setting is offered with the parties');
        self::assertSame(['per_line', 'per_line', ['per_line', 'per_unit']], [$row['value'], $row['default'], $row['choices']]);

        self::assertSame(['per_line', 'per_line'], [$this->entryOf('/invoice-options'), $this->entryOf('/quote-options')]);
        $this->companyChooses($this->company, self::KEY, 'per_unit');
        self::assertSame(['per_unit', 'per_unit'], [$this->entryOf('/invoice-options'), $this->entryOf('/quote-options')]);
    }

    /** Per unit typed, the editor sends the whole line's discount, which the API keeps and works out as it always has. */
    public function testWhatIsStoredStaysTheWholeLinesDiscountWhicheverWayItIsTyped(): void
    {
        $this->companyChooses($this->company, self::KEY, 'per_unit');
        $taxes = static::getContainer()->get(TaxComponentRepository::class);
        $vat = $taxes->ofCodeInCompany('TVA19', $this->company->getId()) ?? self::fail('no TVA19');
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId()) ?? self::fail('no C62');

        // 1.500 off each of 4 units at 10.000: 6.000 off the line, sent as such.
        $this->postJson($this->companyPath().'/invoices', [
            'customerId' => $this->customerId,
            'lines' => [['description' => 'Gobelet', 'quantity' => '4', 'unitId' => $unit->getId()->toRfc4122(), 'unitPriceNet' => '10', 'discountAmount' => '6', 'taxComponentIds' => [$vat->getId()->toRfc4122()]]],
        ]);
        self::assertResponseStatusCodeSame(201);
        $line = $this->arrayAt($this->json(), 'lines')[0];
        self::assertIsArray($line);
        self::assertSame(['6.000', '34.000'], [$line['discountAmount'], $line['net']]);
    }

    private function entryOf(string $options): mixed
    {
        $this->getJson($this->companyPath().$options);
        self::assertResponseIsSuccessful();

        return $this->json()['lineDiscountAmountEntry'] ?? null;
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }
}
