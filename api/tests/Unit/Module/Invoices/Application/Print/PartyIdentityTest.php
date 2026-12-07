<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Invoices\Application\Print;

use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Domain\Model\CustomerTaxRegime;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\Invoices\Application\Print\PartyIdentity;
use App\Module\Invoices\Application\Print\PartyIdentityMissing;
use App\Shared\Domain\Model\PostalAddress;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use App\Tests\Support\EditedFiscalPresets;
use App\Tests\Support\ShippedFiscalPresets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Who an invoice names: the law's floor is code, the same under every preset; a preset may only add to it, each field
 * sourced in docs/fiscal/<CC>.md, and none of the shipped ones does yet.
 */
final class PartyIdentityTest extends TestCase
{
    private Company $company;
    private Establishment $establishment;

    protected function setUp(): void
    {
        $now = new \DateTimeImmutable('2026-12-06 10:00:00');
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', $now);
        $this->company->reviseProfile(new CompanyProfile(legalName: 'Acme SARL', identifiers: ['matricule_fiscal' => '1234567A/B/M/000'], addressLine1: 'Rue de Marseille', city: 'Tunis'), $now);
        $this->establishment = Establishment::create($this->company, 'TUN', 'Tunis', true, $now);
    }

    public function testTodaysPartiesAreNamedWithoutAPostalCode(): void
    {
        (new PartyIdentity(ShippedFiscalPresets::presets()))->assertNamed($this->company, $this->establishment, $this->customer(new PostalAddress('12 rue de Rome', city: 'Tunis')));

        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string, string, string, array<string, string>}> */
    public static function shippedPresets(): iterable
    {
        yield 'Tunisia' => ['TN', 'TND', 'Africa/Tunis', ['matricule_fiscal' => '1234567A/B/M/000']];
        yield 'France' => ['FR', 'EUR', 'Europe/Paris', ['siren' => '732829320', 'siret' => '73282932000074']];
    }

    /**
     * The law asks every invoice to name its customer's address, whatever the preset: an empty one is refused under
     * each shipped preset, and under one asking all it may.
     *
     * @param array<string, string> $identifiers
     */
    #[DataProvider('shippedPresets')]
    public function testNoPresetTakesTheLawsFloorAway(string $country, string $currency, string $zone, array $identifiers): void
    {
        $now = new \DateTimeImmutable('2026-12-06 10:00:00');
        $company = new Company('Acme', $country, $currency, 'fr', $zone, $now);
        $company->reviseProfile(new CompanyProfile(legalName: 'Acme SARL', identifiers: $identifiers, addressLine1: 'Rue de Marseille', postalCode: '1000', city: 'Tunis'), $now);
        $customer = Customer::create($company, 'CLI-0001', new CustomerProfile(CustomerKind::Individual, 'Amel'), null, new CustomerTaxRegime($country, 'standard', 'fiscal.regime.standard', [], null, 0, $now), [], $now);
        $shop = Establishment::create($company, 'TUN', 'Tunis', true, $now);

        foreach (['shipped' => ShippedFiscalPresets::presets(), 'asking all it may' => self::askingAll($country)] as $presets => $read) {
            try {
                (new PartyIdentity($read))->assertNamed($company, $shop, $customer);
                self::fail("$presets: a customer with no address was named.");
            } catch (PartyIdentityMissing $missing) {
                self::assertSame(PartyIdentityMissing::CUSTOMER, $missing->party, $presets);
                self::assertSame(['billingAddressLine1', 'billingCity'], \array_slice($missing->missing, 0, 2), "$presets keeps the law's floor");
            }
        }
    }

    public function testAPresetAskingTheCustomersPostalCodeRefusesAnAddressWithout(): void
    {
        $parties = new PartyIdentity(self::asking(['customer' => ['billingPostalCode']]));

        $refused = $this->refusal($parties, $this->company, $this->customer(new PostalAddress('12 rue de Rome', city: 'Tunis')));
        self::assertSame([PartyIdentityMissing::CUSTOMER, ['billingPostalCode']], [$refused?->party, $refused?->missing]);

        self::assertNull($this->refusal($parties, $this->company, $this->customer(new PostalAddress('12 rue de Rome', postalCode: '1000', city: 'Tunis'))));
    }

    public function testAPresetAskingTheSellersPostalCodeRefusesAProfileWithout(): void
    {
        $refused = $this->refusal(new PartyIdentity(self::asking(['seller' => ['postalCode']])), $this->company, $this->customer(new PostalAddress('12 rue de Rome', city: 'Tunis')));

        self::assertSame([PartyIdentityMissing::SELLER, ['postalCode']], [$refused?->party, $refused?->missing]);
    }

    private static function askingAll(string $country): FiscalPresets
    {
        return self::asking(['seller' => ['postalCode'], 'customer' => ['billingPostalCode']], $country);
    }

    /** @param array<string, list<string>> $fields */
    private static function asking(array $fields, string $country = 'TN'): FiscalPresets
    {
        return EditedFiscalPresets::with($country, static function (array $file) use ($fields): array {
            $file['parties'] = ['required_fields' => $fields];

            return $file;
        });
    }

    private function customer(PostalAddress $address): Customer
    {
        $now = new \DateTimeImmutable('2026-12-06 10:00:00');

        return Customer::create($this->company, 'CLI-0001', new CustomerProfile(CustomerKind::Individual, 'Amel', billingAddress: $address), null, new CustomerTaxRegime('TN', 'standard', 'fiscal.regime.standard', [], null, 0, $now), [], $now);
    }

    private function refusal(PartyIdentity $parties, Company $company, Customer $customer): ?PartyIdentityMissing
    {
        try {
            $parties->assertNamed($company, $this->establishment, $customer);
        } catch (PartyIdentityMissing $missing) {
            return $missing;
        }

        return null;
    }
}
