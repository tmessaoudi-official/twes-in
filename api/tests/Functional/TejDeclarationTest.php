<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Shared\Domain\Model\PostalAddress;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * A month's withholdings as the file the TEJ platform takes (docs/research/tax-data-tunisia.md § 2.2): read with
 * expense.read, for the company acting only, and answered with a reason instead of a file the platform would refuse.
 * It carries every vendor withheld that month out in one file, so it asks who is at the screen again, as every export
 * does, and each file handed out is recorded.
 */
final class TejDeclarationTest extends ApiTestCase
{
    private Company $company;
    private Vendor $vendor;
    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->company->reviseProfile(new CompanyProfile(legalName: 'Acme SARL', identifiers: ['matricule_fiscal' => '1234567A/B/M/000']), self::heldNow());
        $this->vendor = Vendor::create($this->company, 'FRN-0001', new VendorProfile(
            'Sotumag',
            identifiers: ['matricule_fiscal' => '7654321B/A/M/000'],
            email: 'achats@sotumag.tn',
            phone: '71000000',
            address: new PostalAddress('4, rue de Marseille', null, '1000', 'Tunis'),
        ), self::heldNow());
        $this->em()->persist($this->vendor);
        $this->em()->flush();
        $this->today = self::dayAsDate($this->company);
    }

    public function testTheMonthsWithholdingsDownloadAsTheFileNamedAfterTheMatriculeAndTheMonth(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $id = $this->paidExpense('1000', 'RS7_000001');

        $this->exportFile($this->declarationPath());

        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertSame('application/xml; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertSame(\sprintf('attachment; filename=1234567A-%s-0.xml', $this->today->format('Y-m')), $response->headers->get('Content-Disposition'));
        $xml = (string) $response->getContent();
        self::assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $xml);
        foreach ([
            '<Identifiant>1234567A</Identifiant>',
            '<Identifiant>7654321B</Identifiant>',
            "<Ref_certif_chez_declarant>$id</Ref_certif_chez_declarant>",
            '<Operation IdTypeOperation="RS7_000001">',
            // 1000 net at 19 %: 1190 gross, 1.5 % of it 17.850 withheld, 1172.150 handed over.
            '<MontantHT>1000000</MontantHT>', '<MontantTVA>190000</MontantTVA>', '<MontantTTC>1190000</MontantTTC>', '<MontantRS>17850</MontantRS>', '<MontantNetServi>1172150</MontantNetServi>',
            '<DatePayement>'.$this->today->format('d/m/Y').'</DatePayement>',
        ] as $expected) {
            self::assertStringContainsString($expected, $xml);
        }
    }

    #[DataProvider('proofOrNone')]
    public function testWhatThePlatformWouldRefuseIsAnsweredWithAReasonAndThePaymentsThatLackIt(bool $proved): void
    {
        $this->signedIn(['expense.read', 'expense.write'], $proved);

        $this->postJson($this->declarationPath(), null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['nothing_to_declare', ['year' => (int) $this->today->format('Y'), 'month' => (int) $this->today->format('n')]], [$this->json()['code'], $this->json()['params']]);

        $coded = $this->paidExpense('1000', 'RS7_000001');
        $uncoded = $this->paidExpense('2000', null);
        $this->postJson($this->declarationPath(), null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $body = $this->json();
        self::assertSame(['incomplete_expenses', ['count' => 1]], [$body['code'], $body['params']]);
        $expenses = $this->arrayAt($body, 'expenses');
        self::assertCount(1, $expenses);
        self::assertIsArray($expenses[0]);
        self::assertSame([$uncoded, ['operation_code_missing']], [$expenses[0]['expenseId'] ?? null, $expenses[0]['problems'] ?? null]);

        $this->postJson($this->expensePath($uncoded).'/withholding-operation', ['withholdingOperationCode' => 'RS7_000002']);
        self::assertResponseIsSuccessful();
        if (!$proved) {
            // Nothing stops it any more: only the file waits for the proof.
            $this->postJson($this->declarationPath(), null);
            self::assertSame('step_up_required', $this->stringAt($this->json(), 'error'));
            $this->stepUp('password-1234');
        }
        $this->exportFile($this->declarationPath());
        self::assertResponseIsSuccessful('once said, the month is declared');
        self::assertSame(2, substr_count((string) $this->client->getResponse()->getContent(), '<Certificat>'), $coded);

        $this->company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company');
        $this->company->reviseProfile(new CompanyProfile(legalName: 'Acme SARL'), self::heldNow());
        $this->em()->flush();
        $this->postJson($this->declarationPath(), null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('company_matricule_missing', $this->json()['code']);

        $this->postJson($this->companyPath().'/exports/tej.xml?month=2026-13', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'no thirteenth month');
        self::assertSame([['propertyPath' => 'month', 'reason' => 'invalid_value', 'params' => []]], $this->refusals());
    }

    /**
     * The file is made by the import worker from the month as it stands then: what stops it since it was asked for is
     * answered at the fetch in the same words the request would have used, the payments that hold it back listed.
     */
    public function testWhatStopsTheDeclarationOnceAskedForIsAnsweredWhenItIsFetched(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $this->paidExpense('1000', 'RS7_000001');

        $this->postJson($this->declarationPath(), null);
        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        $file = $this->stringAt($this->json(), 'file');
        $this->company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company');
        $this->company->reviseProfile(new CompanyProfile(legalName: 'Acme SARL'), self::heldNow());
        $this->em()->flush();
        $this->deliverQueued();

        $this->client->request('GET', $file);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['company_matricule_missing', []], [$this->json()['code'], $this->json()['params']]);
        self::assertSame([], $this->filesHandedOut(), 'nothing handed out, nothing recorded');
    }

    public function testOnlyTheCompanyActingWithExpenseReadAndTheModuleOnGetsItsFile(): void
    {
        // Made before the first request: the test client reboots the kernel, and with it the entity manager.
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['expense.read'], 'reader');
        $this->createUser('vendors@twes.local', 'password-1234', $this->company, ['vendor.read'], 'vendors');
        $this->signedIn(['expense.read', 'expense.write', 'company.read', 'company.settings']);
        $this->paidExpense('1000', 'RS7_000001');

        $globex = $this->createCompany('Globex');
        $this->exportFile($this->declarationPath($globex));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'another company’s month');

        $this->sendJson('PUT', $this->companyPath().'/modules/recurring_expenses', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/expenses', ['enabled' => false]);
        self::assertResponseIsSuccessful();
        $this->exportFile($this->declarationPath());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'the expenses module is off');
        $this->sendJson('PUT', $this->companyPath().'/modules/expenses', ['enabled' => true]);

        $this->sendJson('POST', '/api/auth/logout');
        $this->login('reader@twes.local', 'password-1234');
        $this->stepUp('password-1234');
        $this->exportFile($this->declarationPath());
        self::assertResponseIsSuccessful('reading the expenses is enough');

        $this->sendJson('POST', '/api/auth/logout');
        $this->login('vendors@twes.local', 'password-1234');
        $this->exportFile($this->declarationPath());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'the vendor book’s permission is not the expenses’');
    }

    public function testTheFileWaitsUntilThePersonProvesWhoTheyAreAgainAndEachFileHandedOutIsRecorded(): void
    {
        $this->signedIn(['expense.read', 'expense.write'], prove: false);
        $this->paidExpense('1000', 'RS7_000001');

        $this->exportFile($this->declarationPath());
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('step_up_required', $this->stringAt($this->json(), 'error'));
        self::assertSame([], $this->filesHandedOut());

        $this->stepUp('password-1234');
        $this->exportFile($this->declarationPath());
        self::assertResponseIsSuccessful();
        $handed = $this->filesHandedOut();
        self::assertCount(1, $handed);
        self::assertSame('export', $handed[0]['entity_type'], 'no open screen reloads on a file handed out');
        self::assertEquals(['subject' => 'tej', 'format' => 'xml', 'filters' => ['month']], json_decode($handed[0]['changes'], true, flags: \JSON_THROW_ON_ERROR), 'every file handed out is recorded in one shape, its filters by name');
    }

    /**
     * A notary paid in words, no vendor record naming them, is withheld from as anybody is: the certificate needs a
     * matricule, and a paid expense that could never name its vendor kept the whole month from being declared.
     */
    public function testAPaidExpenseThatNamesItsPayeeInWordsIsGivenItsVendorAndTheMonthIsDeclared(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $id = $this->paidExpense('1500', 'RS7_000001', 'Maître X');
        $this->postJson($this->declarationPath(), null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $before = $this->client->getResponse()->getContent();
        self::assertStringContainsString('vendor_missing', (string) $before);

        $vendor = $this->vendor->getId()->toRfc4122();
        $this->postJson($this->expensePath($id).'/withholding-operation', ['withholdingOperationCode' => 'RS7_000001', 'vendorId' => $vendor]);
        self::assertResponseIsSuccessful();
        $paid = $this->json();
        self::assertSame([$vendor, 'Sotumag', null, 'paid', '1785.000', '26.775'], [$paid['vendorId'] ?? null, $paid['vendorName'] ?? null, $paid['payee'] ?? null, $paid['status'] ?? null, $paid['amountGross'] ?? null, $paid['withholdingAmount'] ?? null]);
        self::assertSame(['vendorId', 'payee'], $this->fieldsClassified(), 'who changed whom it names is kept, by the fields alone');

        $this->exportFile($this->declarationPath());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<Identifiant>7654321B</Identifiant>', (string) $this->client->getResponse()->getContent());
    }

    /** Naming whom a paid expense paid fills in what was never said: a vendor already named stays, and none is invented. */
    public function testAPaidExpenseKeepsTheVendorItNamesAndTakesNoneItMayNot(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $named = $this->paidExpense('1000', null);
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company');
        $other = Vendor::create($company, 'FRN-9999', new VendorProfile('Autre'), self::heldNow());
        $retired = Vendor::create($company, 'FRN-9998', new VendorProfile('Retiré'), self::heldNow());
        $retired->revise('FRN-9998', new VendorProfile('Retiré'), false, self::heldNow());
        $this->em()->persist($other);
        $this->em()->persist($retired);
        $this->em()->flush();

        $this->postJson($this->expensePath($named).'/withholding-operation', ['withholdingOperationCode' => 'RS7_000001', 'vendorId' => $other->getId()->toRfc4122()]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $this->postJson($this->expensePath($named).'/withholding-operation', ['withholdingOperationCode' => 'RS7_000001']);
        self::assertResponseIsSuccessful();
        self::assertSame($this->vendor->getId()->toRfc4122(), $this->json()['vendorId'] ?? null, 'a vendor not sent is left as it is');

        $unnamed = $this->paidExpense('1500', null, 'Maître X');
        foreach ([$retired->getId()->toRfc4122(), '01890000-0000-7000-8000-000000000000'] as $refused) {
            $this->postJson($this->expensePath($unnamed).'/withholding-operation', ['withholdingOperationCode' => 'RS7_000001', 'vendorId' => $refused]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
            self::assertStringContainsString('unknown_choice', (string) $this->client->getResponse()->getContent());
        }
        $this->getJson($this->expensePath($unnamed));
        self::assertSame(['Maître X', null], [$this->json()['payee'] ?? null, $this->json()['withholdingOperationCode'] ?? null], 'a refusal changes neither');
    }

    /** @return list<string> the fields the last classification is recorded with */
    private function fieldsClassified(): array
    {
        $changes = $this->em()->getConnection()->fetchOne("SELECT changes FROM audit_log WHERE action = 'expense.withholding_classified' ORDER BY at DESC LIMIT 1");
        self::assertIsString($changes);
        $read = json_decode($changes, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($read);
        /** @var list<string> $fields */
        $fields = $read['fields'] ?? [];

        return $fields;
    }

    /** @return list<array{entity_type: string, changes: string}> */
    private function filesHandedOut(): array
    {
        /** @var list<array{entity_type: string, changes: string}> $rows */
        $rows = $this->em()->getConnection()->fetchAllAssociative("SELECT entity_type, changes FROM audit_log WHERE action = 'export.downloaded'");

        return $rows;
    }

    /**
     * A recorded expense of today, paid today at 1.5 % under the code given; its id. One naming its payee in words is
     * left as an earlier release paid it, which withheld from nobody's record.
     */
    private function paidExpense(string $net, ?string $code, ?string $payee = null): string
    {
        $this->postJson($this->companyPath().'/expense-categories', ['name' => 'Achats '.$net, 'parentId' => null, 'isActive' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $category = $this->stringAt($this->json(), 'id');
        $tax = $this->em()->getConnection()->fetchOne('SELECT id FROM tax_component WHERE company_id = ? AND code = ?', [$this->company->getId()->toRfc4122(), 'TVA19']);
        self::assertIsString($tax);
        $this->postJson($this->expensePath(), ['date' => $this->today->format('Y-m-d'), 'reference' => 'F-'.$net, 'description' => 'Achat '.$net, 'vendorId' => $this->vendor->getId()->toRfc4122(), 'payee' => null, 'categoryId' => $category, 'lines' => [['amountNet' => $net, 'taxComponentIds' => [$tax]]], 'notes' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->expensePath($id).'/record', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->expensePath($id).'/pay', ['paymentMethod' => 'transfer', 'paidOn' => $this->today->format('Y-m-d'), 'withholdingRate' => '1.5'] + (null === $code ? [] : ['withholdingOperationCode' => $code]));
        self::assertResponseIsSuccessful();
        if (null !== $payee) {
            $this->em()->getConnection()->executeStatement('UPDATE expense SET vendor_id = NULL, payee = ? WHERE id = ?', [$payee, $id]);
        }

        return $id;
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions, bool $prove = true): void
    {
        $this->createUser('buyer@twes.local', 'password-1234', $this->company, $permissions, 'member');
        $this->login('buyer@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        if ($prove) {
            $this->stepUp('password-1234');
        }
    }

    private function companyPath(?Company $company = null): string
    {
        return '/api/companies/'.($company ?? $this->company)->getId()->toRfc4122();
    }

    private function expensePath(?string $id = null): string
    {
        return $this->companyPath().'/expenses'.(null === $id ? '' : '/'.$id);
    }

    private function declarationPath(?Company $company = null): string
    {
        return $this->companyPath($company).'/exports/tej.xml?month='.$this->today->format('Y-m');
    }
}
