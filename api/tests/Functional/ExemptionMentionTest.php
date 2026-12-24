<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Fiscal\Domain\ValueObject\TaxFamily;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Domain\Model\PostalAddress;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use Symfony\Component\HttpFoundation\Response;

/**
 * A VAT at 0 % states the provision exempting its sales, in the words its company wrote on the tax: France asks that
 * reference on the invoice (CGI ann. II art. 242 nonies A, I 12°, docs/fiscal/FR.md § 4), so an invoice carrying the tax
 * prints it, as it read when it was issued. A country whose texts ask for none is not offered the field.
 */
final class ExemptionMentionTest extends ApiTestCase
{
    private const array WRITER = ['company.read', 'invoice.read', 'invoice.write', 'invoice.issue', 'invoice.credit', 'fiscal.read', 'fiscal.write'];

    private Company $company;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = new Company('Atelier Durand', 'FR', 'EUR', 'fr', 'Europe/Paris', self::heldNow());
        $this->em()->persist($this->company);
        $this->em()->flush();
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->company->reviseProfile(new CompanyProfile(legalName: 'Atelier Durand SARL', identifiers: ['siren' => '732829320', 'siret' => '73282932000074', 'vat_number' => 'FR44732829320'], addressLine1: '12 rue des Forges', postalCode: '69007', city: 'Lyon'), self::heldNow());
        $this->em()->flush();
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($this->company), 'document.late_payment_rate', SettingLevel::Company, 'trois fois le taux d’intérêt légal', null);
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('FR', 'standard');
        self::assertNotNull($regime);
        $this->customer = Customer::create($this->company, 'CLI-0001', new CustomerProfile(CustomerKind::Company, 'Garage Martin', identifiers: ['siren' => '542065479'], billingAddress: new PostalAddress('3 avenue Foch', null, '75016', 'Paris', 'FR')), null, $regime, [], self::heldNow());
        $this->em()->persist($this->customer);
        $this->em()->flush();
        $this->createUser('sales@twes.local', 'password-1234', $this->company, self::WRITER, 'member');
        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    public function testAnInvoiceCarryingAnExemptTaxPrintsWhyAndKeepsItAsIssued(): void
    {
        $exempt = $this->tax('TVA0', '0', 'Exonération de TVA, article 261-4-4° du CGI');
        $id = $this->draft([$this->line('Formation', $exempt), $this->line('Support', $exempt), $this->line('Repas', $this->shipped('TVA20'))]);
        self::assertSame(1, substr_count($this->printed($id), '<p class="mention" dir="auto">Exonération de TVA, article 261-4-4° du CGI</p>'), 'a draft shows it, once however many lines carry the tax');

        $this->postJson($this->invoicePath($id).'/issue', null);
        self::assertResponseIsSuccessful();
        $this->em()->getConnection()->executeStatement("UPDATE tax_component SET exemption_mention = 'Autre motif' WHERE code = 'TVA0'");
        $this->em()->clear();

        $issued = $this->printed($id, '/pdf/current');
        self::assertStringContainsString('Exonération de TVA, article 261-4-4° du CGI', $issued, 'what it was issued with');
        self::assertStringNotContainsString('Autre motif', $issued);
    }

    public function testATaxThatChargesOrSaysNothingPrintsNoExemption(): void
    {
        $charging = $this->tax('TVA6', '6', 'Mention sans objet');
        $silent = $this->tax('TVA0', '0', null);

        $page = $this->printed($this->draft([$this->line('Formation', $charging), $this->line('Support', $silent)]));

        self::assertStringNotContainsString('Mention sans objet', $page);
        self::assertStringNotContainsString('<p class="mention" dir="auto">', $page);
    }

    /** Said before it is numbered, and never refused: whether such an invoice may go out is not the software's to say. */
    public function testWhatIssuingWouldGiveNamesTheVatAtZeroThatSaysNoExemptionAndIssuesAnyway(): void
    {
        $said = $this->tax('TVA0', '0', 'Exonération de TVA, article 261-4-4° du CGI');
        $silent = $this->tax('TVA0B', '0', null);
        $twice = $this->draft([$this->line('Formation', $silent), $this->line('Support', $silent), $this->line('Conseil', $said), $this->line('Repas', $this->shipped('TVA20'))]);

        $this->getJson($this->invoicePath($twice).'/next-number');
        self::assertResponseIsSuccessful();
        self::assertSame([$silent->getName()], $this->json()['taxesWithoutExemption'] ?? null, 'once, however many lines carry it');
        $this->getJson($this->invoicePath($this->draft([$this->line('Conseil', $said)])).'/next-number');
        self::assertSame([], $this->json()['taxesWithoutExemption'] ?? null);

        $this->postJson($this->invoicePath($twice).'/issue', null);
        self::assertResponseIsSuccessful();

        // A country whose texts ask for none has nothing to be told.
        $draft = $this->draft([$this->line('Formation', $silent)]);
        $this->em()->getConnection()->executeStatement("UPDATE company SET fiscal_preset = 'TN' WHERE id = ?", [$this->company->getId()->toRfc4122()]);
        $this->getJson($this->invoicePath($draft).'/next-number');
        self::assertSame([], $this->json()['taxesWithoutExemption'] ?? null);
    }

    public function testTheTaxesSayWhetherTheirExemptionIsPrinted(): void
    {
        self::assertSame(['TVA20' => true], array_intersect_key($this->offered($this->company), ['TVA20' => true]));

        $tunisian = $this->createCompany('Zitouna');
        static::getContainer()->get(ProvisionCompany::class)->handle($tunisian);
        $this->createUser('tunis@twes.local', 'password-1234', $tunisian, ['fiscal.read'], 'member');
        $this->login('tunis@twes.local', 'password-1234');

        $offered = $this->offered($tunisian);
        self::assertNotSame([], $offered);
        self::assertNotContains(true, $offered, 'no Tunisian text asks a mention for an exempt sale (docs/fiscal/TN.md § 7)');
    }

    /** @return array<string, mixed> whether each tax's exemption mention is printed, by code */
    private function offered(Company $company): array
    {
        $this->getJson('/api/companies/'.$company->getId()->toRfc4122().'/tax-components');
        self::assertResponseIsSuccessful();

        $offered = [];
        foreach ($this->jsonList() as $tax) {
            $offered[$this->stringAt($tax, 'code')] = $tax['exemptionMentionPrinted'];
        }

        return $offered;
    }

    private function tax(string $code, string $rate, ?string $mention): TaxComponent
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $tax = TaxComponent::create($company, $code, 'TVA '.$rate.' %', TaxFamily::Vat, $rate, null, null, false, false, $mention, 90, 2, self::heldNow());
        $this->em()->persist($tax);
        $this->em()->flush();

        return $tax;
    }

    private function shipped(string $code): TaxComponent
    {
        $tax = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($tax);

        return $tax;
    }

    /** @return array<string, mixed> */
    private function line(string $description, TaxComponent $tax): array
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);

        return ['description' => $description, 'quantity' => '1', 'unitId' => $unit->getId()->toRfc4122(), 'unitPriceNet' => '100', 'taxComponentIds' => [$tax->getId()->toRfc4122()]];
    }

    /** @param list<array<string, mixed>> $lines */
    private function draft(array $lines): string
    {
        $this->postJson($this->invoicePath(), ['customerId' => $this->customer->getId()->toRfc4122(), 'establishmentId' => null, 'operationCategory' => 'services', 'lines' => $lines]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function printed(string $id, string $pdf = '/pdf'): string
    {
        $this->client->request('GET', $this->invoicePath($id).$pdf);
        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }

    private function invoicePath(?string $id = null): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/invoices'.(null === $id ? '' : '/'.$id);
    }
}
