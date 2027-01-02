<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Settings\Application\PhoneSettings;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\HttpFoundation\Response;

final class EstablishmentsTest extends ApiTestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
    }

    public function testAReaderSeesTheDefaultEstablishmentAndTheShapeOfACode(): void
    {
        $this->signedIn(['company.read']);

        $this->getJson($this->path());

        self::assertResponseIsSuccessful();
        $rows = $this->jsonList();
        self::assertCount(1, $rows);
        self::assertSame('000', $rows[0]['code']);
        self::assertSame('Acme', $rows[0]['name']);
        self::assertTrue($rows[0]['isDefault']);
        self::assertSame('^[0-9]{3}$', $rows[0]['codePattern']);
        self::assertFalse($rows[0]['codeLocked']);
    }

    public function testTheCustomerScreensOwnPermissionReadsThePlaceList(): void
    {
        // A custom role made for the customer screen holds product.read, what the screen itself reads, and not
        // company.read: its place picker would otherwise stay empty, with nothing said.
        $this->signedIn(['product.read']);

        $this->getJson($this->path());

        self::assertResponseIsSuccessful();
        self::assertSame(['Acme'], array_column($this->jsonList(), 'name'));
    }

    public function testARoleWithoutEitherPermissionIsAnsweredAsAStranger(): void
    {
        $this->signedIn(['customer.read']);

        $this->getJson($this->path());

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAnAdministratorAddsAnEstablishmentThatNumbersItsOwnDocuments(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->postJson($this->path(), ['code' => '001', 'name' => 'Agence de Sfax', 'city' => 'Sfax']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $body = $this->json();
        self::assertSame('001', $body['code']);
        self::assertSame('Sfax', $body['city']);
        self::assertFalse($body['isDefault']);

        $this->getJson('/api/companies/'.$this->company->getId()->toRfc4122().'/numbering-series');
        $codes = \array_map(fn (array $row): string => $this->stringAt($row, 'establishmentCode'), $this->jsonList());
        self::assertSame(['000', '000', '000', '000', '000', '001', '001', '001', '001', '001'], $codes);
        $count = $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'establishment.created'");
        self::assertEquals(1, $count);
    }

    /** An establishment's phone is read by its company's country, kept as E.164, refused with an example. */
    public function testAnEstablishmentsPhoneIsReadByItsCompanysCountry(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->postJson($this->path(), ['code' => '001', 'name' => 'Agence de Sfax', 'phone' => '74 400 400']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('+216 74 400 400', $this->json()['phone']);
        $id = $this->stringAt($this->json(), 'id');

        $this->revise($id, ['code' => '001', 'name' => 'Agence de Sfax', 'phone' => '74 400']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'phone', 'reason' => 'phone_length', 'params' => ['example' => '+216 30 010 123', 'callingCode' => '+216']]], $this->refusals());

        $this->em()->getConnection()->executeStatement("UPDATE establishment SET phone = '74 400' WHERE id = ?", [$id]);
        $this->revise($id, ['code' => '001', 'name' => 'Agence de Sfax-Ville', 'phone' => '74 400']);
        self::assertResponseIsSuccessful();
        self::assertSame(['Agence de Sfax-Ville', '74 400'], [$this->json()['name'], $this->json()['phone']]);
    }

    /** An establishment's contact kept from before today's rules is said to check, by field, in the list and on revising. */
    public function testAnEstablishmentsContactKeptFromBeforeTodaysRulesIsSaidToCheck(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->postJson($this->path(), ['code' => '001', 'name' => 'Agence de Sfax', 'phone' => '74 400 400']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame([], $this->json()['contactsToCheck']);
        $id = $this->stringAt($this->json(), 'id');

        $this->em()->getConnection()->executeStatement("UPDATE establishment SET phone = '74 400' WHERE id = ?", [$id]);
        $this->getJson($this->path());
        $rows = array_values(array_filter($this->jsonList(), static fn (array $row): bool => $id === ($row['id'] ?? null)));
        self::assertSame(['phone'], $rows[0]['contactsToCheck'] ?? null);

        $this->revise($id, ['code' => '001', 'name' => 'Agence de Sfax', 'phone' => '74 400 400']);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json()['contactsToCheck']);
    }

    /**
     * Where the platform keeps a phone outside the ranges its country hands out, the establishment says it « À vérifier »,
     * in the list and on revising, in a word of its own (the developer's ruling of 2026-10-29, never silent).
     */
    public function testAPhoneOutsideTheRangesKeptByThePlatformIsSaidToCheck(): void
    {
        $this->em()->persist(new Setting(SettingAddress::platform(), PhoneSettings::OUTSIDE_RANGES, PhoneSettings::KEEP, self::heldNow()));
        $this->em()->flush();
        $this->signedIn(['company.read', 'company.settings']);
        $this->postJson($this->path(), ['code' => '001', 'name' => 'Agence de Sfax', 'phone' => '+216 80 123 456']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['phone_outside_ranges'], $this->json()['contactsToCheck']);
        $id = $this->stringAt($this->json(), 'id');

        $this->getJson($this->path());
        $rows = array_values(array_filter($this->jsonList(), static fn (array $row): bool => $id === ($row['id'] ?? null)));
        self::assertSame(['phone_outside_ranges'], $rows[0]['contactsToCheck'] ?? null);

        $this->revise($id, ['code' => '001', 'name' => 'Agence de Sfax', 'phone' => '74 400 400']);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json()['contactsToCheck']);
    }

    public function testACodeWithoutThePresetsShapeIsUnprocessable(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->postJson($this->path(), ['code' => '12', 'name' => 'Agence']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'code', 'reason' => 'establishment_code', 'params' => ['example' => '000']]], $this->refusals());

        // A code no preset could take is refused by its shape alone, in words that hold under every preset.
        $this->postJson($this->path(), ['code' => 'A B', 'name' => 'Agence']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'code', 'reason' => 'invalid_establishment_code', 'params' => []]], $this->refusals());
    }

    public function testACodeAlreadyUsedIsAConflict(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->postJson($this->path(), ['code' => '000', 'name' => 'Again']);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => 'code', 'reason' => 'establishment_code_taken', 'params' => []]], $this->refusals());

        // A revision taking another establishment's code is refused on the code the same way.
        $this->postJson($this->path(), ['code' => '001', 'name' => 'Agence de Sfax']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->sendJson('PUT', $this->path().'/'.$this->stringAt($this->json(), 'id'), ['version' => 1, 'code' => '000', 'name' => 'Agence de Sfax', 'isDefault' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => 'code', 'reason' => 'establishment_code_taken', 'params' => []]], $this->refusals());
    }

    public function testAnotherEstablishmentBecomesTheDefault(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->postJson($this->path(), ['code' => '001', 'name' => 'Agence de Sfax']);
        $sfax = $this->stringAt($this->json(), 'id');

        $this->revise($sfax, ['code' => '001', 'name' => 'Agence de Sfax', 'isDefault' => true]);

        self::assertResponseIsSuccessful();
        $this->getJson($this->path());
        $defaults = \array_map(fn (array $row): string => $this->stringAt($row, 'code'), array_filter($this->jsonList(), static fn (array $row): bool => true === $row['isDefault']));
        self::assertSame(['001'], array_values($defaults));
    }

    public function testTheDefaultStaysTheDefaultUntilAnotherTakesItsPlace(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->revise($this->idOf('000'), ['code' => '000', 'name' => 'Siège', 'isDefault' => false]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'isDefault', 'reason' => 'default_kept', 'params' => []]], $this->refusals());
    }

    public function testAnAdministratorCorrectsTheDefaultEstablishment(): void
    {
        $this->signedIn(['company.read', 'company.settings']);

        $this->revise($this->idOf('000'), ['code' => '002', 'name' => 'Siège social', 'postalCode' => '1000', 'isDefault' => true]);

        self::assertResponseIsSuccessful();
        $body = $this->json();
        self::assertSame('002', $body['code']);
        self::assertSame('Siège social', $body['name']);
        self::assertSame('1000', $body['postalCode']);
    }

    public function testACodeNumberedDocumentsCarryCannotChangeButTheRestCan(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->em()->getConnection()->executeStatement(
            "UPDATE numbering_series SET last_reset_year = 2026, last_reset_month = 9, next_number = 2 WHERE company_id = ? AND document_type = 'delivery_note'",
            [$this->company->getId()->toRfc4122()],
        );
        $id = $this->idOf('000');

        $this->getJson($this->path());
        self::assertTrue($this->jsonList()[0]['codeLocked']);

        $this->revise($id, ['code' => '002', 'name' => 'Acme', 'isDefault' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('code', $this->stringAt($this->json(), 'detail'));
        self::assertSame([['propertyPath' => 'code', 'reason' => 'code_kept', 'params' => []]], $this->refusals());

        $this->revise($id, ['code' => '000', 'name' => 'Siège social', 'isDefault' => true]);
        self::assertResponseIsSuccessful();
        self::assertSame('Siège social', $this->json()['name']);
        self::assertTrue($this->json()['codeLocked']);
    }

    public function testARevisionOfAVersionSavedSinceIsRefusedAsChangedAndWhatWasSavedStays(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->postJson($this->path(), ['code' => '001', 'name' => 'Agence de Sfax']);
        $sfax = $this->stringAt($this->json(), 'id');
        self::assertSame(1, $this->json()['version']);
        $this->sendJson('PUT', $this->path().'/'.$sfax, ['version' => 1, 'code' => '001', 'name' => 'Agence de Sfax centre', 'isDefault' => false]);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->json()['version']);

        $this->sendJson('PUT', $this->path().'/'.$sfax, ['version' => 1, 'code' => '001', 'name' => 'Agence du port', 'isDefault' => false]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/problems/record-changed', $this->json()['type']);
        $this->getJson($this->path());
        $saved = array_find($this->jsonList(), static fn (array $row): bool => $sfax === $row['id']) ?? self::fail('no Sfax');
        self::assertSame(['Agence de Sfax centre', 2], [$saved['name'], $saved['version']]);
    }

    public function testARevisionThatChangesNothingKeepsItsVersion(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->postJson($this->path(), ['code' => '001', 'name' => 'Agence de Sfax']);
        $sfax = $this->stringAt($this->json(), 'id');

        $this->sendJson('PUT', $this->path().'/'.$sfax, ['version' => 1, 'code' => '001', 'name' => 'Agence de Sfax', 'isDefault' => false]);

        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->json()['version']);
    }

    public function testARevisionSaysWhichVersionItRevises(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->postJson($this->path(), ['code' => '001', 'name' => 'Agence de Sfax']);
        $sfax = $this->stringAt($this->json(), 'id');

        $this->sendJson('PUT', $this->path().'/'.$sfax, ['code' => '001', 'name' => 'Agence du port', 'isDefault' => false]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['version'], array_column($this->arrayAt($this->json(), 'violations'), 'propertyPath'));
    }

    /** A new site's formats are the first one's with its code before them: too long so written, they are refused before a document is. */
    public function testASiteWhoseCopiedFormatWouldGiveNumbersTooLongIsRefusedOnItsCode(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $format = str_repeat('F', 52).'{SEQ:12}';
        $this->keptFormat($format);

        $this->postJson($this->path(), ['code' => '001', 'name' => 'Agence de Sfax']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'code', 'reason' => 'establishment_numbers_too_long', 'params' => ['format' => '{EST}-'.$format, 'max' => 64]]], $this->refusals());
    }

    /** A code kept from before its shape was checked is shorter than one typed today, and so are the numbers printing it. */
    public function testALongerCodeThatWouldMakeNumbersTooLongIsRefused(): void
    {
        $this->signedIn(['company.read', 'company.settings']);
        $this->em()->getConnection()->executeStatement('UPDATE establishment SET code = ? WHERE company_id = ?', ['0', $this->company->getId()->toRfc4122()]);
        $format = '{EST}'.str_repeat('F', 50).'{SEQ:12}';
        $this->keptFormat($format);
        $asked = ['code' => '002', 'name' => 'Siège', 'isDefault' => true];

        $this->revise($this->idOf('0'), $asked);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'code', 'reason' => 'establishment_numbers_too_long', 'params' => ['format' => $format, 'max' => 64]]], $this->refusals());

        $this->keptFormat('{EST}'.str_repeat('F', 49).'{SEQ:12}');
        $this->revise($this->idOf('0'), $asked);
        self::assertResponseIsSuccessful();
    }

    public function testAReaderMayNotAddAnEstablishment(): void
    {
        $this->signedIn(['company.read']);

        $this->postJson($this->path(), ['code' => '001', 'name' => 'Agence']);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAnEstablishmentOfAnotherCompanyIsNotFound(): void
    {
        $globex = $this->createCompany('Globex');
        static::getContainer()->get(ProvisionCompany::class)->handle($globex);
        $theirs = $this->em()->getRepository(\App\Tenancy\Domain\Model\Establishment::class)->findOneBy(['company' => $globex]);
        self::assertNotNull($theirs);
        $this->signedIn(['company.read', 'company.settings']);

        $this->sendJson('PUT', $this->path().'/'.$theirs->getId()->toRfc4122(), ['version' => 1, 'code' => '009', 'name' => 'Hijacked', 'isDefault' => true]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('admin@twes.local', 'password-1234', $this->company, $permissions, 'admin');
        $this->login('admin@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function keptFormat(string $format): void
    {
        $this->em()->getConnection()->executeStatement("UPDATE numbering_series SET format = ?, reset_period = 'never' WHERE company_id = ? AND document_type = 'invoice'", [$format, $this->company->getId()->toRfc4122()]);
    }

    private function path(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().'/establishments';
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

    /**
     * Revises a row at the version the list holds now, as a form opened just before would.
     *
     * @param array<string, mixed> $body
     */
    private function revise(string $id, array $body): void
    {
        $this->getJson($this->path());
        $row = array_find($this->jsonList(), static fn (array $row): bool => $id === $row['id']) ?? self::fail("no row $id");
        $this->sendJson('PUT', $this->path().'/'.$id, ['version' => $row['version'], ...$body]);
    }
}
