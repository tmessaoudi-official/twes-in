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
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\HttpFoundation\Response;

/**
 * A Tunisian company paying the invoice stamp on its monthly declaration says so on its invoices, with its
 * authorization's number and date when it holds one (CDET art. 127, docs/fiscal/TN.md § 4). It is the company's choice
 * on its profile, off until it says so, offered only where the preset words the mention; the mention is kept at issue,
 * so a reprint says it after the company stopped, and the stamp stays in the figures.
 */
final class StampOnDeclarationTest extends ApiTestCase
{
    /** The authorization as the company typed it, read in its own direction inside an Arabic page too. */
    private const string AUTHORIZED = 'Droit de timbre payé sur déclaration, autorisation <bdi>n° 12 du 02/01/2026</bdi>.';
    private const array WRITER = ['company.read', 'company.settings', 'invoice.read', 'invoice.write', 'invoice.issue'];

    private Company $company;
    private string $customerId;
    private string $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Carthage');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $customer = Customer::create($this->company, 'CLI-0001', self::aTunisianBusiness('Garage Ben Salah'), null, $regime, [], self::heldNow());
        $product = Product::create($this->company, 'ART-001', new ProductDetails('Chaise', null, ProductKind::Goods, '100'), $this->unit('C62'), null, [$this->taxId('TVA19')], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->persist($product);
        $this->em()->flush();
        $this->customerId = $customer->getId()->toRfc4122();
        $this->productId = $product->getId()->toRfc4122();
        $this->createUser('sales@twes.tn', 'password-1234', $this->company, self::WRITER, 'member');
        $this->login('sales@twes.tn', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    public function testATunisianCompanyMaySayItPaysTheStampOnDeclarationAndItsProfileSaysSo(): void
    {
        $this->getJson($this->companyPath().'/profile');
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['offersStampOnDeclaration'], 'Tunisia words the mention');
        self::assertSame([false, null], [$this->json()['stampOnDeclaration'], $this->json()['stampAuthorization']], 'off until the company says so');

        $this->stampOnDeclaration(true, ' n° 12 du 02/01/2026 ');

        self::assertSame([true, 'n° 12 du 02/01/2026'], [$this->json()['stampOnDeclaration'], $this->json()['stampAuthorization']]);
        $fields = $this->em()->getConnection()->fetchOne("SELECT changes->>'fields' FROM audit_log WHERE action = 'company.profile_revised' ORDER BY at DESC LIMIT 1");
        self::assertIsString($fields);
        self::assertSame(['stampOnDeclaration', 'stampAuthorization'], json_decode($fields, true, 512, \JSON_THROW_ON_ERROR), 'audited by their names, as every profile field');
    }

    public function testAnInvoiceIssuedSaysItAndKeepsSayingItWhileTheStampStaysInItsFigures(): void
    {
        $this->stampOnDeclaration(true, 'n° 12 du 02/01/2026');
        $this->postJson($this->invoicePath(), ['customerId' => $this->customerId, 'establishmentId' => null, 'lines' => [['productId' => $this->productId, 'quantity' => '1']]]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');

        $this->postJson($this->invoicePath($id).'/issue', null);
        self::assertResponseIsSuccessful();
        $this->getJson($this->invoicePath($id));
        $issued = $this->json();
        self::assertContains('fiscal.mention.tn.stamp_on_declaration_authorized', $this->arrayAt($issued, 'mentions'));
        self::assertContains('TIMBRE', array_column($this->arrayAt($issued, 'fixedTaxes'), 'code'), 'paid on declaration, the stamp is still charged');

        $this->stampOnDeclaration(false, null);
        $this->client->request('GET', $this->invoicePath($id).'/pdf/current');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::AUTHORIZED, (string) $this->client->getResponse()->getContent(), 'an issued invoice keeps what was true when it was issued');
    }

    public function testAFrenchCompanyMayNotSayIt(): void
    {
        $atelier = new Company('Atelier', 'FR', 'EUR', 'fr', 'Europe/Paris', self::heldNow());
        $this->em()->persist($atelier);
        $this->em()->flush();
        $this->createUser('admin@twes.fr', 'password-1234', $atelier, ['company.read', 'company.settings'], 'admin');
        $this->login('admin@twes.fr', 'password-1234');
        $path = '/api/companies/'.$atelier->getId()->toRfc4122().'/profile';
        $this->getJson($path);
        self::assertFalse($this->json()['offersStampOnDeclaration']);

        $this->sendJson('PUT', $path, [...$this->revisable($this->json()), 'stampOnDeclaration' => true]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringStartsWith('stampOnDeclaration: ', $this->stringAt($this->json(), 'detail'));
    }

    private function stampOnDeclaration(bool $pays, ?string $authorization): void
    {
        $this->getJson($this->companyPath().'/profile');
        $this->sendJson('PUT', $this->companyPath().'/profile', [...$this->revisable($this->json()), 'stampOnDeclaration' => $pays, 'stampAuthorization' => $authorization]);
        self::assertResponseIsSuccessful();
    }

    /**
     * @param array<string, mixed> $profile
     *
     * @return array<string, mixed>
     */
    private function revisable(array $profile): array
    {
        return array_intersect_key($profile, array_flip(['version', 'name', 'legalName', 'legalForm', 'identifiers', 'addressLine1', 'addressLine2', 'postalCode', 'city', 'email', 'phone', 'website', 'iban', 'bic', 'vatRegime', 'invoiceFooterText', 'latePenaltyText', 'vatOnDebits', 'stampOnDeclaration', 'stampAuthorization']));
    }

    private function unit(string $code): \App\Fiscal\Domain\Model\Unit
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($unit);

        return $unit;
    }

    private function taxId(string $code): \Symfony\Component\Uid\Uuid
    {
        $tax = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($tax);

        return $tax->getId();
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }

    private function invoicePath(?string $id = null): string
    {
        return $this->companyPath().'/invoices'.(null === $id ? '' : '/'.$id);
    }
}
