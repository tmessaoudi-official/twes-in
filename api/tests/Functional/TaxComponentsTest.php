<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Shared\Application\Languages;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/** A company's taxes: listed by anyone who may read them, added and revised by whoever may write them. */
final class TaxComponentsTest extends ApiTestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
    }

    public function testAReaderListsThePresetsTaxesInOrder(): void
    {
        $this->signedIn(['fiscal.read']);

        $this->getJson($this->path());

        self::assertResponseIsSuccessful();
        $rows = $this->jsonList();
        self::assertSame(['TVA19', 'TVA13', 'TVA7', 'FODEC', 'TIMBRE', 'RS1'], array_column($rows, 'code'));
        $fodec = $rows[3];
        self::assertSame('levy', $fodec['family']);
        self::assertSame('percentage_line', $fodec['kind']);
        self::assertSame('1.000', $fodec['rate']);
        self::assertTrue($fodec['entersVatBase']);
    }

    public function testAWriterAddsATax(): void
    {
        $this->signedIn(['fiscal.read', 'fiscal.write']);

        $this->postJson($this->path(), ['code' => 'TVA12', 'name' => 'TVA 12 %', 'family' => 'vat', 'rate' => '12', 'sortOrder' => 35]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $body = $this->json();
        self::assertSame('TVA12', $body['code']);
        self::assertSame('12.000', $body['rate']);
        self::assertTrue($body['isActive']);
        self::assertIsString($body['id']);
    }

    public function testATaxCarriesItsNameInEachLanguageDocumentsPrintInAndAWriterRevisesThem(): void
    {
        $this->signedIn(['fiscal.read', 'fiscal.write']);
        $this->getJson($this->path());
        $stamp = $this->jsonList()[4];
        self::assertSame(['TIMBRE', ['ar' => 'معلوم الطابع الجبائي', 'en' => 'Stamp duty']], [$stamp['code'], $stamp['names']]);

        $this->postJson($this->path(), ['code' => 'TVA12', 'name' => 'TVA 12 %', 'names' => ['de' => 'MwSt'], 'family' => 'vat', 'rate' => '12', 'sortOrder' => 35]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['not_one_of', ['choices' => implode(', ', static::getContainer()->get(Languages::class)->documents())]], $this->refusalOf('names'));

        $this->postJson($this->path(), ['code' => 'TVA12', 'name' => 'TVA 12 %', 'names' => ['en' => 'VAT 12%'], 'family' => 'vat', 'rate' => '12', 'sortOrder' => 35]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['en' => 'VAT 12%'], $this->json()['names']);
    }

    public function testAWriterRevisesATaxButNotItsCodeOrFamily(): void
    {
        $this->signedIn(['fiscal.read', 'fiscal.write']);
        $stamp = $this->idOf('TIMBRE');

        $this->sendJson('PUT', $this->path().'/'.$stamp, ['version' => 1, 'code' => 'OTHER', 'family' => 'vat', 'name' => 'Droit de timbre', 'amount' => '1.500', 'isDefault' => true, 'isActive' => true, 'sortOrder' => 50]);

        self::assertResponseIsSuccessful();
        $body = $this->json();
        self::assertSame('TIMBRE', $body['code']);
        self::assertSame('stamp', $body['family']);
        self::assertSame('1.500', $body['amount']);
        self::assertSame('Droit de timbre', $body['name']);
    }

    public function testATaxIsDeactivatedRatherThanDeleted(): void
    {
        $this->signedIn(['fiscal.read', 'fiscal.write']);

        $this->sendJson('PUT', $this->path().'/'.$this->idOf('TVA7'), ['version' => 1, 'name' => 'TVA 7 %', 'rate' => '7', 'isActive' => false, 'sortOrder' => 30]);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->json()['isActive']);
    }

    public function testADuplicateCodeIsAConflict(): void
    {
        $this->signedIn(['fiscal.read', 'fiscal.write']);

        $this->postJson($this->path(), ['code' => 'TVA19', 'name' => 'Again', 'family' => 'vat', 'rate' => '19']);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => 'code', 'reason' => 'tax_code_taken', 'params' => []]], $this->refusals(), 'said on the code, where the form says it');
    }

    public function testAFiscalRuleTheEntityRefusesIsUnprocessable(): void
    {
        $this->signedIn(['fiscal.read', 'fiscal.write']);

        $this->postJson($this->path(), ['code' => 'STAMP2', 'name' => 'Stamp', 'family' => 'stamp', 'rate' => '1', 'amount' => '1']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'rate', 'reason' => 'invalid_value', 'params' => []]], $this->refusals());

        // What the form lets through and the rule refuses: a rate past 100, said on the rate with the limit.
        $this->postJson($this->path(), ['code' => 'TVA150', 'name' => 'TVA 150 %', 'family' => 'vat', 'rate' => '150', 'sortOrder' => 35]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'rate', 'reason' => 'at_most', 'params' => ['max' => 100]]], $this->refusals());
    }

    public function testAMalformedShapeIsUnprocessable(): void
    {
        $this->signedIn(['fiscal.read', 'fiscal.write']);

        $this->postJson($this->path(), ['code' => 'lower case', 'name' => '', 'family' => 'luxury']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testAReaderMayNotWrite(): void
    {
        $this->signedIn(['fiscal.read']);

        $this->postJson($this->path(), ['code' => 'TVA12', 'name' => 'TVA 12 %', 'family' => 'vat', 'rate' => '12']);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testATaxOfAnotherCompanyIsNotFound(): void
    {
        $globex = $this->createCompany('Globex');
        static::getContainer()->get(ProvisionCompany::class)->handle($globex);
        $this->signedIn(['fiscal.read', 'fiscal.write']);
        $theirs = $this->em()->getRepository(\App\Fiscal\Domain\Model\TaxComponent::class)->findOneBy(['company' => $globex, 'code' => 'TVA19']);
        self::assertNotNull($theirs);

        $this->sendJson('PUT', $this->path().'/'.$theirs->getId()->toRfc4122(), ['version' => 1, 'name' => 'Hijacked', 'rate' => '0', 'isActive' => true, 'sortOrder' => 0]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testACompanyTheCallerHasNothingToDoWithLooksAbsent(): void
    {
        $globex = $this->createCompany('Globex');
        $this->signedIn(['fiscal.read']);

        $this->getJson('/api/companies/'.$globex->getId()->toRfc4122().'/tax-components');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAnAnonymousCallerIsRefused(): void
    {
        $this->getJson($this->path());

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testAnUnknownComponentIsNotFound(): void
    {
        $this->signedIn(['fiscal.read', 'fiscal.write']);

        $this->sendJson('PUT', $this->path().'/'.Uuid::v7()->toRfc4122(), ['version' => 1, 'name' => 'Ghost', 'rate' => '1', 'isActive' => true, 'sortOrder' => 0]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testRevisionsAreAudited(): void
    {
        $this->signedIn(['fiscal.read', 'fiscal.write']);

        $this->sendJson('PUT', $this->path().'/'.$this->idOf('TVA13'), ['version' => 1, 'name' => 'TVA 13 %', 'rate' => '13.5', 'isActive' => true, 'sortOrder' => 20]);

        self::assertResponseIsSuccessful();
        $count = $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'tax_component.revised'");
        self::assertEquals(1, $count);
    }

    public function testARevisionOfAVersionSavedSinceIsRefusedAsChangedAndWhatWasSavedStays(): void
    {
        $this->signedIn(['fiscal.read', 'fiscal.write']);
        $id = $this->idOf('TVA13');
        $this->sendJson('PUT', $this->path().'/'.$id, ['version' => 1, 'name' => 'TVA 13 %', 'rate' => '13.5', 'isActive' => true, 'sortOrder' => 20]);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->json()['version']);

        $this->sendJson('PUT', $this->path().'/'.$id, ['version' => 1, 'name' => 'TVA 13 %', 'rate' => '14', 'isActive' => true, 'sortOrder' => 20]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/problems/record-changed', $this->json()['type']);
        $this->getJson($this->path());
        $saved = array_values(array_filter($this->jsonList(), static fn (array $row): bool => $id === $row['id']))[0];
        self::assertSame(['13.500', 2], [$saved['rate'], $saved['version']]);
    }

    public function testARevisionThatChangesNothingKeepsItsVersion(): void
    {
        $this->signedIn(['fiscal.read', 'fiscal.write']);
        $this->getJson($this->path());
        $row = array_values(array_filter($this->jsonList(), static fn (array $row): bool => 'TVA7' === $row['code']))[0];

        $this->sendJson('PUT', $this->path().'/'.$this->stringAt($row, 'id'), ['version' => 1, 'name' => $row['name'], 'rate' => $row['rate'], 'isDefault' => $row['isDefault'], 'isActive' => true, 'sortOrder' => $row['sortOrder']]);

        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->json()['version']);
    }

    /**
     * A tax keeps the accounts the accountant posts it to, one for sales and one for purchases, as the company's chart
     * writes them: no number is shipped and none is checked but for its length. A revision naming none keeps them, an
     * empty one takes it away.
     */
    public function testATaxKeepsTheAccountsItIsPostedToOnSalesAndOnPurchases(): void
    {
        $this->signedIn(['fiscal.read', 'fiscal.write']);
        $id = $this->idOf('TVA7');
        $this->getJson($this->path());
        $row = array_values(array_filter($this->jsonList(), static fn (array $row): bool => $id === $row['id']))[0];
        self::assertSame([null, null], [$row['salesAccount'], $row['purchasesAccount']], 'no account is shipped');

        $this->sendJson('PUT', $this->path().'/'.$id, ['version' => 1, 'name' => 'TVA 7 %', 'rate' => '7', 'isActive' => true, 'sortOrder' => 30, 'salesAccount' => ' 4366-07 ', 'purchasesAccount' => '4366.2']);
        self::assertResponseIsSuccessful();
        self::assertSame(['4366-07', '4366.2', 2], [$this->json()['salesAccount'], $this->json()['purchasesAccount'], $this->json()['version']]);

        $this->sendJson('PUT', $this->path().'/'.$id, ['version' => 2, 'name' => 'TVA 7 %', 'rate' => '7', 'isActive' => true, 'sortOrder' => 30]);
        self::assertSame(['4366-07', '4366.2', 2], [$this->json()['salesAccount'], $this->json()['purchasesAccount'], $this->json()['version']], 'a revision naming no account keeps them');

        $this->sendJson('PUT', $this->path().'/'.$id, ['version' => 2, 'name' => 'TVA 7 %', 'rate' => '7', 'isActive' => true, 'sortOrder' => 30, 'salesAccount' => '', 'purchasesAccount' => str_repeat('4', 21)]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['purchasesAccount'], array_column($this->arrayAt($this->json(), 'violations'), 'propertyPath'));

        $this->sendJson('PUT', $this->path().'/'.$id, ['version' => 2, 'name' => 'TVA 7 %', 'rate' => '7', 'isActive' => true, 'sortOrder' => 30, 'salesAccount' => '']);
        self::assertSame([null, '4366.2'], [$this->json()['salesAccount'], $this->json()['purchasesAccount']], 'an empty account is none');

        // The tax form offers « Comptes » when a tax is created too: what is typed there is kept, not only on a revision.
        $this->postJson($this->path(), ['code' => 'TVA12', 'name' => 'TVA 12 %', 'family' => 'vat', 'rate' => '12', 'sortOrder' => 35, 'salesAccount' => '4366-12', 'purchasesAccount' => '']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['4366-12', null], [$this->json()['salesAccount'], $this->json()['purchasesAccount']], 'a new tax keeps its accounts');
    }

    public function testARevisionSaysWhichVersionItRevises(): void
    {
        $this->signedIn(['fiscal.read', 'fiscal.write']);

        $this->sendJson('PUT', $this->path().'/'.$this->idOf('TVA7'), ['name' => 'TVA 7 %', 'rate' => '7', 'isActive' => true, 'sortOrder' => 30]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['version'], array_column($this->arrayAt($this->json(), 'violations'), 'propertyPath'));
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('accountant@twes.local', 'password-1234', $this->company, $permissions, 'accountant');
        $this->login('accountant@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function path(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/tax-components';
    }

    private function idOf(string $code): string
    {
        $this->getJson($this->path());
        foreach ($this->jsonList() as $row) {
            if ($row['code'] === $code) {
                return $this->stringAt($row, 'id');
            }
        }
        self::fail("no $code");
    }
}
