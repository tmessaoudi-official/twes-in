<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Calculation\RoundingPoint;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\ValueObject\TaxFamily;
use App\Module\Expenses\Domain\Model\Expense;
use App\Module\Expenses\Domain\ValueObject\ExpenseAmounts;
use App\Module\Expenses\Domain\ValueObject\ExpenseDetails;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Shared\Application\ListLimits;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Unit\Files\Application\AttachmentsTest;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class ExpensesTest extends ApiTestCase
{
    private Company $company;
    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->vendor = Vendor::create($this->company, 'FRN-0001', new VendorProfile('Sotumag', paymentTermsDays: 30), self::heldNow());
        $this->em()->persist($this->vendor);
        $this->em()->flush();
    }

    public function testTheOptionsSayWhatAnExpenseAsksFor(): void
    {
        $this->signedIn(['expense.read']);

        $this->getJson($this->companyPath().'/expense-options');

        self::assertResponseIsSuccessful();
        $options = $this->json();
        self::assertSame(['TND', 3], [$options['currency'], $options['currencyScale']]);
        self::assertSame(['transfer', 'cash', 'check', 'card', 'other'], $options['paymentMethods']);
        $codes = array_column($this->arrayAt($options, 'taxes'), 'code');
        self::assertContains('TVA19', $codes);
        self::assertContains('FODEC', $codes);
        self::assertNotContains('TIMBRE', $codes, 'only a rate on the net taxes an expense');
        self::assertNotContains('RS1', $codes);
        self::assertArrayNotHasKey('vendors', $options, 'the book is asked for a few at a time, not handed over');
    }

    /**
     * The vendors the expense form offers while a person types (docs/SPEC.md § 7, 2026-09-17, ruling 3), under the
     * EXPENSE's permission: writing an expense is enough, reading the vendor book is not asked for. A vendor already
     * named is answered by id whether or not it is still active — an expense recorded last year still names who it
     * was paid to.
     */
    public function testTheVendorPickerAnswersTheFewTheExpenseFormNeeds(): void
    {
        $retired = Vendor::create($this->company, 'FRN-9999', new VendorProfile('Ancienne Papeterie'), self::heldNow());
        $retired->revise('FRN-9999', new VendorProfile('Ancienne Papeterie'), false, self::heldNow());
        $this->em()->persist($retired);
        $this->em()->flush();
        $this->signedIn(['expense.read']);

        $this->getJson($this->companyPath().'/expense-options/vendors?q=sotumag');

        self::assertResponseIsSuccessful();
        $picks = $this->jsonList();
        self::assertCount(1, $picks);
        self::assertSame(['id', 'number', 'name', 'paymentTermsDays', 'defaultExpenseCategoryId'], array_keys($picks[0]));
        self::assertSame(['FRN-0001', 'Sotumag', 30, null], [$picks[0]['number'], $picks[0]['name'], $picks[0]['paymentTermsDays'], $picks[0]['defaultExpenseCategoryId']]);

        $this->getJson($this->companyPath().'/expense-options/vendors');
        self::assertResponseIsSuccessful();
        self::assertSame(['FRN-0001'], array_column($this->jsonList(), 'number'), 'a retired vendor is not offered');

        $this->getJson($this->companyPath().'/expense-options/vendors?ids[]='.$retired->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
        self::assertSame(['FRN-9999'], array_column($this->jsonList(), 'number'), 'but is answered where an expense names it');
    }

    /** The placement's whole point, and its mirror: the vendor book's own permission does not open this. */
    public function testTheVendorPermissionDoesNotAnswerTheExpenseFormsPicker(): void
    {
        $this->signedIn(['vendor.read']);

        $this->getJson($this->companyPath().'/expense-options/vendors');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testCategoriesFormATreeNamedOnceAndAreSwitchedOffByARevision(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);

        $vehicles = $this->category('Véhicules');
        $fuel = $this->category('Carburant', $vehicles);
        $this->postJson($this->companyPath().'/expense-categories', ['name' => 'Carburant', 'parentId' => null, 'isActive' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => 'name', 'reason' => 'name_taken', 'params' => []]], $this->refusals(), 'said under the name, as every refused field is');
        $this->sendJson('PUT', $this->companyPath().'/expense-categories/'.$fuel, ['name' => 'Véhicules', 'parentId' => $vehicles, 'isActive' => true, 'version' => 1]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame([['propertyPath' => 'name', 'reason' => 'name_taken', 'params' => []]], $this->refusals(), 'said under the name, as every refused field is');

        $this->sendJson('PUT', $this->companyPath().'/expense-categories/'.$vehicles, ['name' => 'Véhicules', 'parentId' => $fuel, 'isActive' => true, 'version' => 1]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'parentId', 'reason' => 'under_itself', 'params' => []]], $this->refusals());
        $this->sendJson('PUT', $this->companyPath().'/expense-categories/'.$vehicles, ['name' => 'Véhicules', 'parentId' => '01920000-0000-7000-8000-000000000000', 'isActive' => true, 'version' => 1]);
        self::assertSame([['propertyPath' => 'parentId', 'reason' => 'unknown_choice', 'params' => []]], $this->refusals(), 'a category no longer there');

        $this->sendJson('PUT', $this->companyPath().'/expense-categories/'.$fuel, ['name' => 'Carburant', 'parentId' => $vehicles, 'isActive' => false, 'version' => 1]);
        self::assertResponseIsSuccessful();
        $this->getJson($this->companyPath().'/expense-categories');
        self::assertSame([['Carburant', $vehicles, false], ['Véhicules', null, true]], \array_map(static fn (array $row) => [$row['name'], $row['parentId'], $row['isActive']], $this->jsonList()));
        $this->getJson($this->companyPath().'/expense-options');
        self::assertSame(['Véhicules'], array_column($this->arrayAt($this->json(), 'categories'), 'name'), 'an inactive category is not offered');
        $this->sendJson('DELETE', $this->companyPath().'/expense-categories/'.$fuel);
        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
    }

    public function testACategoryRevisedOverAVersionSavedSinceIsRefusedAndOneWithoutAVersionToo(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $fuel = $this->category('Carburant');
        $path = $this->companyPath().'/expense-categories/'.$fuel;
        $this->sendJson('PUT', $path, ['name' => 'Carburant', 'parentId' => null, 'isActive' => true, 'version' => 1]);
        self::assertSame(1, $this->json()['version'], 'a revision that changes nothing keeps its version');
        $this->sendJson('PUT', $path, ['name' => 'Gazole', 'parentId' => null, 'isActive' => true, 'version' => 1]);
        self::assertSame(2, $this->json()['version']);

        $this->sendJson('PUT', $path, ['name' => 'Essence', 'parentId' => null, 'isActive' => true, 'version' => 1]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/problems/record-changed', $this->json()['type']);

        $this->sendJson('PUT', $path, ['name' => 'Essence', 'parentId' => null, 'isActive' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['version'], array_column($this->arrayAt($this->json(), 'violations'), 'propertyPath'));
        $this->getJson($this->companyPath().'/expense-categories');
        self::assertSame([['Gazole', 2]], \array_map(static fn (array $row): array => [$row['name'], $row['version']], $this->jsonList()));
    }

    public function testARevisionOfAVersionSavedSinceIsRefusedAsChangedAndWhatWasSavedStays(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $this->postJson($this->path(), $this->expense());
        $id = $this->stringAt($this->json(), 'id');
        self::assertSame(1, $this->json()['version']);

        $this->sendJson('PUT', $this->path($id), $this->expense(['version' => 1, 'description' => 'Gasoil octobre']));
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->json()['version']);

        $this->sendJson('PUT', $this->path($id), $this->expense(['version' => 1, 'description' => 'Gasoil novembre']));

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/problems/record-changed', $this->json()['type']);
        $this->getJson($this->path($id));
        self::assertSame(['Gasoil octobre', 2], [$this->json()['description'], $this->json()['version']]);
    }

    public function testARevisionOfItsLinesAloneMovesTheVersion(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $taxed = $this->line('100')[0];
        $free = $this->line('50', false)[0];
        $this->postJson($this->path(), $this->expense(['lines' => [$taxed, $free]]));
        $id = $this->stringAt($this->json(), 'id');
        $gross = $this->json()['amountGross'];

        // The same lines in another order: every total stays, and only the lines say the expense changed.
        $this->sendJson('PUT', $this->path($id), $this->expense(['version' => 1, 'lines' => [$free, $taxed]]));

        self::assertResponseIsSuccessful();
        self::assertSame($gross, $this->json()['amountGross']);
        self::assertSame(2, $this->json()['version']);
        $this->sendJson('PUT', $this->path($id), $this->expense(['version' => 1, 'description' => 'Gasoil octobre']));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
    }

    public function testABillTakesAsManyLinesAsAnyDocumentAndOneMoreIsRefused(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $this->postJson($this->path(), $this->expense(['lines' => array_fill(0, 51, $this->line('10')[0])]));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $lines = $this->json()['lines'];
        self::assertIsArray($lines);
        self::assertCount(51, $lines, 'a bill of more than fifty lines is kept whole');

        $most = static::getContainer()->getParameter('app.list_limits')[ListLimits::DOCUMENT_LINES];
        $this->postJson($this->path(), $this->expense(['reference' => 'F-2026-119', 'lines' => array_fill(0, $most + 1, $this->line('1')[0])]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'lines', 'reason' => 'too_many_entries', 'params' => []]], $this->refusals());
    }

    public function testARevisionThatChangesNothingKeepsItsVersion(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $this->postJson($this->path(), $this->expense());
        $id = $this->stringAt($this->json(), 'id');

        $this->sendJson('PUT', $this->path($id), $this->expense(['version' => 1]));

        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->json()['version']);
    }

    public function testARevisionSaysWhichVersionItRevises(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $this->postJson($this->path(), $this->expense());
        $id = $this->stringAt($this->json(), 'id');

        $this->sendJson('PUT', $this->path($id), $this->expense(['description' => 'Gasoil octobre']));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['version'], array_column($this->arrayAt($this->json(), 'violations'), 'propertyPath'));
    }

    /**
     * An expense recorded and not yet paid is late once its due day, the vendor's terms counted from its day, and the
     * days of grace the company gives have passed on the company's own day; a draft or a paid one never is.
     */
    public function testAnExpenseToPayIsLateOnceItsDueDayAndTheCompanysGraceHavePassed(): void
    {
        $this->signedIn(['expense.read', 'expense.write', 'company.read', 'company.settings']);
        $fuel = $this->category('Carburant');
        $recorded = function (string $date) use ($fuel): string {
            $this->postJson($this->path(), $this->expense(['date' => $date, 'categoryId' => $fuel]));
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $id = $this->stringAt($this->json(), 'id');
            $this->postJson($this->path($id).'/record', null);
            self::assertResponseIsSuccessful();

            return $id;
        };
        $dueYesterday = $recorded(self::dayOf($this->company, '-31 days'));
        $dueToday = $recorded(self::dayOf($this->company, '-30 days'));
        $this->postJson($this->path(), $this->expense(['date' => self::dayOf($this->company, '-40 days')]));
        $draft = $this->stringAt($this->json(), 'id');
        $late = function (): array {
            $this->getJson($this->path());
            self::assertResponseIsSuccessful();

            return array_column($this->jsonList(), 'late', 'id');
        };

        $shown = $late();
        self::assertSame([true, false, false], [$shown[$dueYesterday] ?? null, $shown[$dueToday] ?? null, $shown[$draft] ?? null], 'due yesterday is late; due today is not yet; a draft owes nothing');

        // The list's « En retard » finds the rows showing it, alone or beside a status, and its chip counts them.
        $asked = function (string $query): array {
            $this->getJson($this->path().'?'.$query);
            self::assertResponseIsSuccessful($query);
            $ids = array_column($this->jsonList(), 'id');
            sort($ids);

            return $ids;
        };
        $counted = function (): mixed {
            $this->getJson($this->companyPath().'/expense-status-counts');
            self::assertResponseIsSuccessful();

            return $this->arrayAt($this->json(), 'statuses')['late'] ?? null;
        };
        $both = [$dueYesterday, $draft];
        sort($both);
        self::assertSame([[$dueYesterday], $both, 1], [$asked('status[]=late'), $asked('status[]=late&status[]=draft'), $counted()]);
        $this->getJson($this->path($dueYesterday));
        self::assertTrue($this->json()['late'], 'its page says the same');

        $this->sendJson('PUT', $this->companyPath().'/settings/expense.late_grace_days', ['level' => 'company', 'value' => 1]);
        self::assertResponseIsSuccessful();
        self::assertFalse($late()[$dueYesterday], 'one day of grace: due yesterday is not late yet');
        self::assertSame([[], 0], [$asked('status[]=late'), $counted()], 'the filter counts the same grace');

        $this->sendJson('PUT', $this->companyPath().'/settings/expense.late_grace_days', ['level' => 'company', 'value' => 0]);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path($dueYesterday).'/pay', ['paymentMethod' => 'cash', 'paidOn' => self::dayOf($this->company)]);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->json()['late'], 'paid, it owes nothing more');
        self::assertSame([[], 0], [$asked('status[]=late'), $counted()]);
    }

    public function testAWriterDraftsAnExpenseWhoseFiguresComeFromTheNetAndTheRate(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $fuel = $this->category('Carburant');

        $this->postJson($this->path(), $this->expense(['categoryId' => $fuel]));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $created = $this->json();
        self::assertSame(
            ['draft', '2026-09-10', 'F-2026-118', 'Sotumag', 'Carburant', '100.005', '19.001', '0.000', '119.006', 'TND', '2026-10-10', null, null, 0],
            [$created['status'], $created['date'], $created['reference'], $created['vendorName'], $created['categoryName'], $created['amountNet'], $created['taxAmount'], $created['fixedAmount'], $created['amountGross'], $created['currency'], $created['dueDate'], $created['paymentMethod'], $created['paidOn'], $created['attachmentCount']],
        );
        self::assertSame([['code' => 'TVA19', 'kind' => 'percentage_line', 'rate' => '19.000', 'base' => '100.005', 'workedOut' => '19.001', 'amount' => '19.001']], $this->arrayAt($created, 'taxes'));
        self::assertSame([['amountNet' => '100.005', 'taxComponentIds' => [$this->taxId('TVA19')], 'taxCodes' => ['TVA19']]], $this->arrayAt($created, 'lines'));
        $this->getJson($this->path($this->stringAt($created, 'id')));
        self::assertResponseIsSuccessful();
        $this->getJson($this->path());
        self::assertCount(1, $this->jsonList());
        self::assertSame('[]', $this->em()->getConnection()->fetchOne("SELECT changes::text FROM audit_log WHERE action = 'expense.created'"));
    }

    /**
     * Not every payee is a vendor on file (docs/SPEC.md § 7, 2026-09-27 18:34): a car park, a notary. Expenses stand
     * without the Vendors module, name such a payee in words, and never name one twice.
     */
    public function testAnExpenseNamesItsPayeeInWordsAndStandsWithoutTheVendorsModule(): void
    {
        $this->signedIn(['expense.read', 'expense.write', 'company.read', 'company.settings']);

        $this->postJson($this->path(), $this->expense(['payee' => 'Parking Lafayette']));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a vendor and a payee together');
        self::assertStringContainsString('payee', (string) $this->client->getResponse()->getContent());
        $this->postJson($this->path(), $this->expense(['payee' => str_repeat('x', 161)]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a payee over 160 characters');
        $this->postJson($this->path(), $this->expense());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $fromVendor = $this->stringAt($this->json(), 'id');

        // Orders to vendors need the vendors module, so they go first.
        $this->sendJson('PUT', $this->companyPath().'/modules/purchases', ['enabled' => false]);
        self::assertResponseIsSuccessful();
        $this->sendJson('PUT', $this->companyPath().'/modules/vendors', ['enabled' => false]);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path(), $this->expense(['vendorId' => null, 'payee' => '  Parking Lafayette ']));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'expenses stay on while Vendors is off');
        $created = $this->json();
        self::assertSame(['Parking Lafayette', null, null], [$created['payee'], $created['vendorId'], $created['vendorName']]);
        $this->getJson($this->path($this->stringAt($created, 'id')));
        self::assertSame('Parking Lafayette', $this->json()['payee']);

        $this->postJson($this->path(), $this->expense());
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a vendor named while Vendors is off');
        self::assertStringContainsString('vendorId', (string) $this->client->getResponse()->getContent());
        $this->sendJson('PUT', $this->path($fromVendor), $this->expense(['version' => 1, 'description' => 'Gasoil octobre']));
        self::assertResponseIsSuccessful();
        self::assertSame(['Gasoil octobre', 'Sotumag'], [$this->json()['description'], $this->json()['vendorName']], 'a draft keeps the vendor it has');
        $this->getJson($this->companyPath().'/expense-options/vendors');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'no vendor to pick while Vendors is off');

        // The list's column reads the vendor, else the payee, and sorts by what it reads: Parking before Sotumag.
        $this->getJson($this->path().'?order[vendor]=asc');
        self::assertSame(['Parking Lafayette', 'Sotumag'], \array_map(static fn (array $row): mixed => $row['payee'] ?? $row['vendorName'], $this->jsonList()));
    }

    public function testWhatTheShapeOrTheCompanyRefusesAnswersUnprocessableNamingTheField(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $stamp = $this->taxId('TIMBRE');

        foreach ([
            'description' => ['description' => ''],
            'amountNet' => ['lines' => $this->line('0')],
            'amountNet ' => ['lines' => $this->line('1.2345')],
            'date' => ['date' => '15/09/2026'],
            'reference' => ['reference' => str_repeat('x', 65)],
            'lines[0].taxComponentIds' => ['lines' => [['amountNet' => '100', 'taxComponentIds' => [$stamp]]]],
            'documentTaxComponentIds' => ['documentTaxComponentIds' => [$this->taxId('TVA19')]],
            'printedTaxes' => ['printedTaxes' => [['code' => 'TVA19', 'amount' => '19.100']]],
            'categoryId' => ['categoryId' => '01920000-0000-7000-8000-000000000000'],
            'vendorId' => ['vendorId' => '01920000-0000-7000-8000-000000000000'],
        ] as $field => $change) {
            $this->postJson($this->path(), $this->expense($change));
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $field);
            self::assertStringContainsString(trim($field), (string) $this->client->getResponse()->getContent(), $field);
        }
        $this->getJson($this->path());
        self::assertCount(0, $this->jsonList());
    }

    /** The form's rules and the bill's answer one shape, under the reasons a file is refused with. */
    public function testARefusalNamesItsFieldAndAReasonTheScreenTranslates(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        [$vat, $reduced, $stamp] = [$this->taxId('TVA19'), $this->taxId('TVA7'), $this->taxId('TIMBRE')];
        $vatName = $this->em()->getConnection()->fetchOne('SELECT name FROM tax_component WHERE id = ?', [$vat]);
        self::assertIsString($vatName);
        $stampName = $this->em()->getConnection()->fetchOne('SELECT name FROM tax_component WHERE id = ?', [$stamp]);
        self::assertIsString($stampName);
        $withheld = $this->taxId('RS1');
        $withheldName = $this->em()->getConnection()->fetchOne('SELECT name FROM tax_component WHERE id = ?', [$withheld]);
        self::assertIsString($withheldName);
        $absent = '01920000-0000-7000-8000-000000000000';

        foreach ([
            'description' => [['description' => ''], 'value_required', []],
            'description ' => [['description' => str_repeat('a', 201)], 'invalid_text', ['max' => 200]],
            'reference' => [['reference' => str_repeat('x', 65)], 'invalid_text', ['max' => 64]],
            'payee' => [['vendorId' => null, 'payee' => str_repeat('x', 161)], 'invalid_text', ['max' => 160]],
            'payee ' => [['payee' => 'Parking Lafayette'], 'payee_with_vendor', []],
            'date' => [['date' => '15/09/2026'], 'not_a_date', []],
            'lines[0].amountNet' => [['lines' => $this->line('1.2345')], 'invalid_amount', ['decimals' => 3]],
            'lines[0].amountNet ' => [['lines' => $this->line('0')], 'invalid_amount', ['decimals' => 3]],
            'lines[0].taxComponentIds' => [['lines' => [['amountNet' => '100', 'taxComponentIds' => [$stamp]]]], 'tax_on_document', ['tax' => $stampName]],
            'lines[1].taxComponentIds' => [['lines' => [['amountNet' => '100', 'taxComponentIds' => [$vat]], ['amountNet' => '50', 'taxComponentIds' => [$vat, $reduced]]]], 'one_vat_rate', []],
            'lines[0].taxComponentIds ' => [['lines' => [['amountNet' => '100', 'taxComponentIds' => [$absent]]]], 'unknown_tax', []],
            'lines[0].taxComponentIds  ' => [['lines' => [['amountNet' => '100', 'taxComponentIds' => [$vat, $vat]]]], 'tax_twice', ['tax' => $vatName]],
            'lines[0].amountNet  ' => [['lines' => [['amountNet' => '99999999999', 'taxComponentIds' => [$vat]]]], 'amount_too_large', []],
            'documentTaxComponentIds' => [['documentTaxComponentIds' => [$absent]], 'unknown_tax', []],
            'documentTaxComponentIds ' => [['documentTaxComponentIds' => [$vat]], 'tax_on_line', ['tax' => $vatName]],
            'documentTaxComponentIds  ' => [['documentTaxComponentIds' => [$stamp, $stamp]], 'tax_twice', ['tax' => $stampName]],
            // A withholding is neither a line's nor the bill's: told to move it to the other, a person would be refused there too.
            'documentTaxComponentIds   ' => [['documentTaxComponentIds' => [$withheld]], 'withheld_when_paid', ['tax' => $withheldName]],
            'lines[0].taxComponentIds   ' => [['lines' => [['amountNet' => '100', 'taxComponentIds' => [$withheld]]]], 'withheld_when_paid', ['tax' => $withheldName]],
            'printedTaxes' => [['printedTaxes' => [['code' => 'TVA19', 'amount' => '19.100']]], 'printed_tax_off', ['code' => 'TVA19', 'tolerance' => '0.001']],
            // A rate on two lines may print one unit of the last decimal off per line: the text says the bound checked.
            'printedTaxes ' => [['lines' => [['amountNet' => '100', 'taxComponentIds' => [$vat]], ['amountNet' => '50', 'taxComponentIds' => [$vat]]], 'printedTaxes' => [['code' => 'TVA19', 'amount' => '29.000']]], 'printed_tax_off', ['code' => 'TVA19', 'tolerance' => '0.002']],
            'categoryId' => [['categoryId' => $absent], 'unknown_choice', []],
            'vendorId' => [['vendorId' => $absent], 'unknown_choice', []],
        ] as $field => [$change, $reason, $params]) {
            $this->postJson($this->path(), $this->expense($change));

            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $field);
            self::assertSame([['propertyPath' => trim($field), 'reason' => $reason, 'params' => $params]], $this->refusals(), $field);
        }

        // A revision answers the same way.
        $this->postJson($this->path(), $this->expense());
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->sendJson('PUT', $this->path($this->stringAt($this->json(), 'id')), $this->expense(['version' => 1, 'categoryId' => $absent]));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'categoryId', 'reason' => 'unknown_choice', 'params' => []]], $this->refusals());
    }

    public function testRecordingNeedsACategoryAndFreezesTheExpenseWhichIsThenPaidOnADayThatHappened(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $today = self::dayAsDate($this->company);
        $this->postJson($this->path(), $this->expense(['date' => $today->modify('-10 days')->format('Y-m-d')]));
        $id = $this->stringAt($this->json(), 'id');

        $this->postJson($this->path($id).'/record', null);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'categoryId', 'reason' => 'value_required', 'params' => []]], $this->refusals());
        $this->postJson($this->path($id).'/pay', ['paymentMethod' => 'cash', 'paidOn' => $today->format('Y-m-d')]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a draft is not paid');
        self::assertSame(['expense_draft_not_paid', []], $this->refusedWholeAs(), 'the reason it is said with');

        $this->sendJson('PUT', $this->path($id), $this->expense(['version' => 1, 'date' => $today->modify('-10 days')->format('Y-m-d'), 'categoryId' => $this->category('Carburant'), 'lines' => $this->line('200')]));
        self::assertResponseIsSuccessful();
        $changes = $this->em()->getConnection()->fetchOne("SELECT changes::text FROM audit_log WHERE action = 'expense.revised'");
        self::assertIsString($changes);
        self::assertSame(['fields' => ['lines', 'categoryId']], json_decode($changes, true));
        $this->postJson($this->path($id).'/record', null);
        self::assertResponseIsSuccessful();
        self::assertSame('recorded', $this->json()['status']);
        $this->postJson($this->path($id).'/record', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'recorded once');
        self::assertSame(['expense_recorded_already', []], $this->refusedWholeAs(), 'the reason it is said with');

        $this->sendJson('PUT', $this->path($id), $this->expense(['version' => $this->versionOf($id), 'categoryId' => null]));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['expense_not_draft_changed', []], $this->refusedWholeAs(), 'the reason it is said with');
        self::assertStringNotContainsString('record-changed', (string) $this->client->getResponse()->getContent(), 'refused as recorded, not as stale');
        // Sent again as the screen held it before its answer was lost: the state it stands in is said, never a save since.
        $this->sendJson('PUT', $this->path($id), $this->expense(['version' => $this->versionOf($id) - 1, 'categoryId' => null]));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a resend with the version the screen held');
        self::assertSame(['expense_not_draft_changed', []], $this->refusedWholeAs(), 'said as its state, not as a save since');
        foreach (['paid_before_expense' => $today->modify('-11 days'), 'paid_after_today' => $today->modify('+1 day')] as $reason => $impossible) {
            $this->postJson($this->path($id).'/pay', ['paymentMethod' => 'cash', 'paidOn' => $impossible->format('Y-m-d')]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $impossible->format('Y-m-d'));
            self::assertSame([['propertyPath' => 'paidOn', 'reason' => $reason, 'params' => []]], $this->refusals());
        }
        $this->postJson($this->path($id).'/pay', ['paymentMethod' => 'bitcoin', 'paidOn' => $today->format('Y-m-d')]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->postJson($this->path($id).'/pay', ['paymentMethod' => 'transfer', 'paidOn' => $today->modify('-2 days')->format('Y-m-d')]);
        self::assertResponseIsSuccessful();
        self::assertSame(['paid', 'transfer', $today->modify('-2 days')->format('Y-m-d')], [$this->json()['status'], $this->json()['paymentMethod'], $this->json()['paidOn']]);
        $this->postJson($this->companyPath().'/record-removals', ['subject' => 'expense', 'ids' => [$id]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'only a draft is deleted');
        self::assertSame(['expense.created', 'expense.revised', 'expense.recorded', 'expense.paid'], $this->em()->getConnection()->fetchFirstColumn("SELECT action FROM audit_log WHERE entity_type = 'expense' ORDER BY at, id"));
    }

    public function testTheHomeSummaryAddsUpWhatWasRecordedThisMonthAgainstTheSameDaysOfLastMonth(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $category = $this->category('Carburant');
        $today = self::dayAsDate($this->company);
        $first = $today->modify('first day of this month');
        // The first of a month is always inside the days compared; two years back is inside neither.
        $made = function (\DateTimeImmutable $day, string $net, bool $record) use ($category): string {
            $this->postJson($this->path(), $this->expense(['date' => $day->format('Y-m-d'), 'lines' => $this->line($net), 'categoryId' => $category]));
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $gross = $this->stringAt($this->json(), 'amountGross');
            if ($record) {
                $this->postJson($this->path($this->stringAt($this->json(), 'id')).'/record', null);
                self::assertResponseIsSuccessful();
            }

            return $gross;
        };
        $a = $made($first, '100', true);
        $b = $made($first, '50', true);
        $made($first, '999', false);
        $c = $made($first->modify('-1 month'), '70', true);
        $made($first->modify('-2 years'), '5000', true);

        $this->getJson($this->companyPath().'/expense-summary');

        self::assertResponseIsSuccessful();
        $summary = $this->json();
        self::assertSame([Decimal::format(Decimal::of($a)->add(Decimal::of($b)), 3), $c, 'TND', 3, $today->format('Y-m-d')], [$summary['month'], $summary['lastMonth'], $summary['currency'], $summary['currencyScale'], $summary['today']], 'drafts and other days are left out');

        $this->sendJson('POST', '/api/auth/logout');
        $this->createUser('nobody@twes.local', 'password-1234', $this->em()->find(Company::class, $this->company->getId()), ['company.read'], 'outsider');
        $this->login('nobody@twes.local', 'password-1234');
        $this->getJson($this->companyPath().'/expense-summary');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'without expense.read it is a stranger\'s answer');
    }

    public function testPayingASupplierWithholdsThePresetsRateFromOneThousandDinarsAndAnotherRateWhenSaid(): void
    {
        // docs/SPEC.md § 7, 2026-09-24 11:40 (RPT-09): the TN preset's RS1, 1 % from 1 000 TND taxes included.
        $this->signedIn(['expense.read', 'expense.write']);
        $today = self::dayAsDate($this->company);
        $recorded = function (string $net): string {
            $this->postJson($this->path(), $this->expense(['categoryId' => $this->category('Fournitures '.$net), 'lines' => $this->line($net)]));
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
            $id = $this->stringAt($this->json(), 'id');
            $this->postJson($this->path($id).'/record', null);
            self::assertResponseIsSuccessful();

            return $id;
        };
        $withheld = fn (): array => [$this->json()['withholdingRate'] ?? null, $this->json()['withholdingAmount'] ?? null, $this->json()['amountPaid'] ?? null];
        $pay = fn (string $id, ?string $rate = null) => $this->postJson($this->path($id).'/pay', ['paymentMethod' => 'transfer', 'paidOn' => $today->format('Y-m-d')] + (null === $rate ? [] : ['withholdingRate' => $rate]));

        $large = $recorded('1000');
        $this->getJson($this->path($large));
        self::assertSame(['1190.000', '1.000'], [$this->json()['amountGross'], $this->json()['suggestedWithholdingRate'] ?? null], 'what the pay dialog proposes');
        $pay($large);
        self::assertResponseIsSuccessful();
        self::assertSame(['1.000', '11.900', '1178.100'], $withheld(), 'no rate said: the preset\'s');
        self::assertNull($this->json()['suggestedWithholdingRate'] ?? null, 'a paid expense proposes nothing');

        $small = $recorded('840');
        $this->getJson($this->path($small));
        self::assertSame(['999.600', null], [$this->json()['amountGross'], $this->json()['suggestedWithholdingRate'] ?? null], 'under the threshold, taxes included');
        $pay($small);
        self::assertSame([null, null, '999.600'], $withheld());

        $exempt = $recorded('2000');
        $pay($exempt, '101');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'withholdingRate', 'reason' => 'invalid_withholding_rate', 'params' => []]], $this->refusals());
        $pay($exempt, '0');
        self::assertResponseIsSuccessful();
        self::assertSame([null, null, '2380.000'], $withheld(), 'an exempt supplier: said so, nothing withheld');

        $other = $recorded('1500');
        $pay($other, '1.5');
        self::assertSame(['1.500', '26.775', '1758.225'], $withheld(), 'another rate, said by who pays');
    }

    /** docs/fiscal/TN.md § 5a: the stamp is in neither the threshold nor the base; and of two rates none is chosen for the payer. */
    public function testAWithholdingIsProposedOnTheBillWithoutItsStampAndByNoneOfTwoRates(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $recorded = function (string $net, string ...$onDocument): string {
            $this->postJson($this->path(), $this->expense(['categoryId' => $this->category('Achats '.$net), 'lines' => $this->line($net), 'documentTaxComponentIds' => $onDocument]));
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
            $id = $this->stringAt($this->json(), 'id');
            $this->postJson($this->path($id).'/record', null);
            self::assertResponseIsSuccessful();

            return $id;
        };
        $unsaid = function (string $id, string $gross, string $why): void {
            $this->getJson($this->path($id));
            self::assertSame([$gross, null], [$this->json()['amountGross'], $this->json()['suggestedWithholdingRate'] ?? null], $why);
            $this->postJson($this->path($id).'/pay', ['paymentMethod' => 'transfer', 'paidOn' => self::dayOf($this->company)]);
            self::assertResponseIsSuccessful();
            self::assertSame([null, null, $gross], [$this->json()['withholdingRate'] ?? null, $this->json()['withholdingAmount'] ?? null, $this->json()['amountPaid'] ?? null], $why);
        };

        $unsaid($recorded('840', $this->taxId('TIMBRE')), '1000.600', '999.600 without its stamp, under the threshold');

        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertNotNull($company);
        $this->em()->persist(TaxComponent::create($company, 'RS15', 'Retenue 1,5 %', TaxFamily::Withholding, '1.5', null, '1000', false, false, null, 9, 3, self::heldNow()));
        $this->em()->flush();
        $unsaid($recorded('1000'), '1190.000', 'two rates: which one is the payer\'s to say');
    }

    /** The certificate of a withholding names whom it was withheld from: said or suggested, none is made from nobody. */
    public function testAWithholdingIsRefusedUntilTheExpenseNamesItsVendorWhichThePaymentMaySay(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $recorded = function (string $net): string {
            $this->postJson($this->path(), $this->expense(['vendorId' => null, 'payee' => 'Maître X', 'categoryId' => $this->category('Actes '.$net), 'lines' => $this->line($net)]));
            $id = $this->stringAt($this->json(), 'id');
            $this->postJson($this->path($id).'/record', null);
            self::assertResponseIsSuccessful();

            return $id;
        };
        $pay = fn (string $id, ?string $rate = null, ?string $vendor = null) => $this->postJson($this->path($id).'/pay', ['paymentMethod' => 'transfer', 'paidOn' => self::dayOf($this->company), 'vendorId' => $vendor, 'withholdingRate' => $rate]);
        $refused = [['propertyPath' => 'vendorId', 'reason' => 'withholding_vendor_missing', 'params' => []]];

        $id = $recorded('1000');
        foreach (['the rate suggested' => null, 'a rate said' => '1.5'] as $case => $rate) {
            $pay($id, $rate);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $case);
            self::assertSame($refused, $this->refusals(), $case);
        }
        $this->getJson($this->path($id));
        self::assertSame(['recorded', 'Maître X'], [$this->json()['status'], $this->json()['payee'] ?? null], 'a refusal pays nothing');

        $vendor = $this->vendor->getId()->toRfc4122();
        $pay($id, '1.5', $vendor);
        self::assertResponseIsSuccessful();
        self::assertSame(['paid', $vendor, null, '17.850'], [$this->json()['status'], $this->json()['vendorId'] ?? null, $this->json()['payee'] ?? null, $this->json()['withholdingAmount'] ?? null], 'the vendor chosen as it is paid takes the place of the words');
        self::assertSame(['paymentMethod', 'paidOn', 'vendorId', 'payee', 'withholdingRate'], $this->fieldsOf('expense.paid'));

        $pay($recorded('2000'), '0');
        self::assertResponseIsSuccessful();
        self::assertSame(['paid', 'Maître X'], [$this->json()['status'], $this->json()['payee'] ?? null], 'nothing withheld names nobody');
        $pay($recorded('10'));
        self::assertResponseIsSuccessful();
    }

    /** What was paid was paid: only whom it names is put right, and what is read by vendor follows. */
    public function testAPaidExpensesWrongVendorIsPutRightAndBackUnderAnyPreset(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $this->em()->getConnection()->executeStatement('UPDATE company SET fiscal_preset = :preset WHERE id = :id', ['preset' => 'FR', 'id' => $this->company->getId()->toRfc4122()]);
        $wrong = $this->vendor->getId()->toRfc4122();
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? self::fail('the company');
        $other = Vendor::create($company, 'FRN-0777', new VendorProfile('Somatug'), self::heldNow());
        $this->em()->persist($other);
        $this->em()->flush();
        $right = $other->getId()->toRfc4122();
        $this->postJson($this->path(), $this->expense(['categoryId' => $this->category('Achats')]));
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($id).'/record', null);
        $this->postJson($this->path($id).'/vendor', ['vendorId' => $right]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(['expense_not_paid_vendor', []], $this->refusedWholeAs());
        $this->postJson($this->path($id).'/pay', ['paymentMethod' => 'cash', 'paidOn' => self::dayOf($this->company), 'withholdingRate' => '0']);
        self::assertResponseIsSuccessful();
        $gross = $this->json()['amountGross'];

        foreach ([null, '01890000-0000-7000-8000-000000000000'] as $none) {
            $this->postJson($this->path($id).'/vendor', ['vendorId' => $none]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
            self::assertSame([['propertyPath' => 'vendorId', 'reason' => null === $none ? 'value_required' : 'unknown_choice', 'params' => []]], $this->refusals());
        }
        foreach (['put right' => [$right, 'Somatug', $wrong], 'taken back' => [$wrong, 'Sotumag', $right]] as $case => [$named, $name, $before]) {
            $this->postJson($this->path($id).'/vendor', ['vendorId' => $named]);
            self::assertResponseIsSuccessful($case);
            self::assertSame([$named, $name, 'paid', $gross], [$this->json()['vendorId'] ?? null, $this->json()['vendorName'] ?? null, $this->json()['status'], $this->json()['amountGross']], $case);
            foreach ([$named => 1, $before => 0] as $vendor => $count) {
                $this->getJson($this->path().'?vendorId='.$vendor);
                self::assertSame($count, $this->json()['totalItems'] ?? null, $case);
            }
        }
        self::assertSame(['vendorId'], $this->fieldsOf('expense.vendor_corrected'), 'kept by the field alone');
        $this->postJson($this->path($id).'/vendor', ['vendorId' => $wrong]);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'expense.vendor_corrected'"), 'the same vendor again changes nothing');
    }

    /** docs/research/tax-data-tunisia.md § 2.2: the TEJ operation a withholding is declared under, said by who pays. */
    public function testATejOperationIsSaidWhenPayingOrGivenAfterwardsAndTheOptionsOfferTheCodes(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $today = self::dayAsDate($this->company);
        $this->getJson($this->companyPath().'/expense-options');
        $codes = $this->arrayAt($this->json(), 'withholdingOperationCodes');
        self::assertCount(47, $codes);
        self::assertSame(['code' => 'RS1_000002', 'label' => 'Loyers servis à des résidents établis'], $codes[1]);

        $recorded = function (): string {
            $this->postJson($this->path(), $this->expense(['categoryId' => $this->category('Achats '.bin2hex(random_bytes(3))), 'lines' => $this->line('1000')]));
            $id = $this->stringAt($this->json(), 'id');
            $this->postJson($this->path($id).'/record', null);
            self::assertResponseIsSuccessful();

            return $id;
        };
        $pay = fn (string $id, ?string $code) => $this->postJson($this->path($id).'/pay', ['paymentMethod' => 'transfer', 'paidOn' => $today->format('Y-m-d'), 'withholdingRate' => '1.5'] + (null === $code ? [] : ['withholdingOperationCode' => $code]));

        $said = $recorded();
        $pay($said, 'RS99_000001');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('withholdingOperationCode', (string) $this->client->getResponse()->getContent());
        $pay($said, 'RS7_000001');
        self::assertResponseIsSuccessful();
        self::assertSame(['1.500', 'RS7_000001'], [$this->json()['withholdingRate'], $this->json()['withholdingOperationCode']]);
        $this->getJson($this->path($said));
        self::assertSame('RS7_000001', $this->json()['withholdingOperationCode']);

        $unsaid = $recorded();
        $this->postJson($this->path($unsaid).'/withholding-operation', ['withholdingOperationCode' => 'RS7_000002']);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'a recorded expense has no payment to classify');
        self::assertSame(['expense_not_paid_classified', []], $this->refusedWholeAs(), 'the reason it is said with');
        $pay($unsaid, null);
        self::assertNull($this->json()['withholdingOperationCode'], 'nobody said: nothing is guessed');
        $this->postJson($this->path($unsaid).'/withholding-operation', ['withholdingOperationCode' => 'RS7_000002']);
        self::assertResponseIsSuccessful();
        self::assertSame(['paid', 'RS7_000002'], [$this->json()['status'], $this->json()['withholdingOperationCode']]);
        $this->postJson($this->path($unsaid).'/withholding-operation', ['withholdingOperationCode' => 'not-a-code']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $changes = $this->em()->getConnection()->fetchOne("SELECT changes::text FROM audit_log WHERE action = 'expense.withholding_classified'");
        self::assertIsString($changes);
        self::assertSame(['fields' => ['withholdingOperationCode']], json_decode($changes, true));
    }

    /** Only a direct call reaches it: a company outside Tunisia is offered no TEJ operation to pick. */
    public function testATejOperationIsRefusedOnItsFieldOutsideTunisiaWhetherPaidOrClassifiedAfter(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $today = self::dayAsDate($this->company);
        $recorded = function (): string {
            $this->postJson($this->path(), $this->expense(['categoryId' => $this->category('Achats '.bin2hex(random_bytes(3))), 'lines' => $this->line('1000')]));
            $id = $this->stringAt($this->json(), 'id');
            $this->postJson($this->path($id).'/record', null);
            self::assertResponseIsSuccessful();

            return $id;
        };
        $unsaid = $recorded();
        $this->postJson($this->path($unsaid).'/pay', ['paymentMethod' => 'transfer', 'paidOn' => $today->format('Y-m-d')]);
        self::assertResponseIsSuccessful();
        $said = $recorded();
        $this->em()->getConnection()->executeStatement('UPDATE company SET fiscal_preset = :preset WHERE id = :id', ['preset' => 'FR', 'id' => $this->company->getId()->toRfc4122()]);
        $refused = [['propertyPath' => 'withholdingOperationCode', 'reason' => 'tej_outside_tunisia', 'params' => []]];

        $this->postJson($this->path($said).'/pay', ['paymentMethod' => 'transfer', 'paidOn' => $today->format('Y-m-d'), 'withholdingOperationCode' => 'RS7_000001']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($refused, $this->refusals());
        $this->postJson($this->path($unsaid).'/withholding-operation', ['withholdingOperationCode' => 'RS7_000001']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($refused, $this->refusals());
    }

    public function testACompanyOutsideTunisiaIsOfferedNoTejOperation(): void
    {
        $durand = new Company('Durand', 'FR', 'EUR', 'fr', 'Europe/Paris', self::heldNow());
        $this->em()->persist($durand);
        $this->em()->flush();
        $this->createUser('achats@durand.fr', 'password-1234', $durand, ['expense.read'], 'member');
        $this->login('achats@durand.fr', 'password-1234');

        $this->getJson('/api/companies/'.$durand->getId()->toRfc4122().'/expense-options');

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json()['withholdingOperationCodes'] ?? null);
    }

    /** The payment's withholding field and its hint read the company's own withholdings, never words fixed for Tunisia. */
    public function testTheOptionsNameTheCompanysWithholdingsWithTheirRateAndThreshold(): void
    {
        $this->signedIn(['expense.read']);
        $this->getJson($this->companyPath().'/expense-options');

        self::assertResponseIsSuccessful();
        self::assertSame([['code' => 'RS1', 'rate' => '1.000', 'threshold' => '1000.000']], \array_map(
            static fn (mixed $withholding): array => \is_array($withholding) ? array_intersect_key($withholding, ['code' => 1, 'rate' => 1, 'threshold' => 1]) : [],
            $this->arrayAt($this->json(), 'withholdings'),
        ));

        $durand = new Company('Durand', 'FR', 'EUR', 'fr', 'Europe/Paris', self::heldNow());
        $this->em()->persist($durand);
        $this->em()->flush();
        $this->createUser('retenues@durand.fr', 'password-1234', $durand, ['expense.read'], 'member');
        $this->login('retenues@durand.fr', 'password-1234');
        $this->getJson('/api/companies/'.$durand->getId()->toRfc4122().'/expense-options');

        self::assertSame([], $this->json()['withholdings'] ?? null);
    }

    /** A euro has two decimals: a net finer than that is told two, however much finer it is. */
    public function testANetFinerThanTheCurrencyIsToldTheCurrencysDecimals(): void
    {
        $durand = new Company('Durand', 'FR', 'EUR', 'fr', 'Europe/Paris', self::heldNow());
        $this->em()->persist($durand);
        $this->em()->flush();
        $this->createUser('achats@durand.fr', 'password-1234', $durand, ['expense.read', 'expense.write'], 'member');
        $this->login('achats@durand.fr', 'password-1234');

        foreach (['10.005', '10.0055'] as $net) {
            $this->postJson('/api/companies/'.$durand->getId()->toRfc4122().'/expenses', $this->expense(['vendorId' => null, 'payee' => 'Station Total', 'lines' => $this->line($net, false)]));

            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $net);
            self::assertSame([['propertyPath' => 'lines[0].amountNet', 'reason' => 'invalid_amount', 'params' => ['decimals' => 2]]], $this->refusals(), $net);
        }
    }

    public function testAPageOfTheListCostsTheSameStatementsWhateverTheRowsItHolds(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        foreach (range(1, 6) as $n) {
            $this->postJson($this->path(), $this->expense(['reference' => 'F-2026-10'.$n]));
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            if (0 === $n % 2) {
                $this->uploadFile($this->path($this->stringAt($this->json(), 'id')).'/attachments', 'recu.pdf', AttachmentsTest::PDF);
                self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            }
        }
        $this->em()->clear();

        $statements = [1 => $this->statementsForAPageOf($this->path(), 1), 6 => $this->statementsForAPageOf($this->path(), 6)];

        self::assertSame($statements[1], $statements[6], 'six rows cost what one does (audit PF-07)');
        // Measured 11 on 2026-09-25 (16 for six rows before), the session and the company's checks included, plus one:
        // the read of whether the person ended this session (the connected devices screen), made on every signed-in request,
        // and two for the page's bills: their lines with the rates, then their taxes; and one for how the company's screens
        // name a vendor merged away, and one for the days of grace before an expense to pay reads « En retard ».
        self::assertLessThanOrEqual(16, $statements[6]);
        $counts = array_column($this->jsonList(), 'attachmentCount', 'reference');
        ksort($counts);
        self::assertSame(['F-2026-101' => 0, 'F-2026-102' => 1, 'F-2026-103' => 0, 'F-2026-104' => 1, 'F-2026-105' => 0, 'F-2026-106' => 1], $counts, 'each row still counts its own');
    }

    public function testAReceiptIsAttachedByItsBytesListedDownloadedAndDetachedWhileTheExpenseIsADraft(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $this->postJson($this->path(), $this->expense(['categoryId' => $this->category('Carburant')]));
        $id = $this->stringAt($this->json(), 'id');

        $this->uploadFile($this->path($id).'/attachments', 'C:\\fakepath\\recu.pdf', AttachmentsTest::PDF);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $receipt = $this->json();
        $receiptId = $this->stringAt($receipt, 'id');
        self::assertSame(['recu.pdf', 'application/pdf', \strlen(AttachmentsTest::PDF)], [$receipt['name'], $receipt['mime'], $receipt['size']]);

        $types = implode(',', $this->typesTaken());
        foreach (['text named like a PDF' => ['facture.pdf', 'Bonjour', 'file_type', ['types' => $types]], 'nothing' => ['vide.pdf', '', 'file_empty', []]] as $case => [$name, $contents, $reason, $params]) {
            $this->uploadFile($this->path($id).'/attachments', $name, $contents);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $case);
            self::assertSame([['propertyPath' => 'file', 'reason' => $reason, 'params' => $params]], $this->refusals(), $case);
        }
        $this->uploadFile($this->path($id).'/attachments', 'recu.pdf', AttachmentsTest::PDF, 'document');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'no part named file');
        self::assertSame([['propertyPath' => 'file', 'reason' => 'value_required', 'params' => []]], $this->refusals(), 'no part named file');

        $this->getJson($this->path($id).'/attachments');
        self::assertResponseIsSuccessful();
        self::assertSame([$receiptId], array_column($this->jsonList(), 'id'));
        $this->getJson($this->path($id));
        self::assertSame(1, $this->json()['attachmentCount']);

        $this->client->request('GET', $this->path($id).'/attachments/'.$receiptId.'/content');
        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertSame(AttachmentsTest::PDF, $response->getContent());
        self::assertSame(['application/pdf', 'nosniff'], [$response->headers->get('content-type'), $response->headers->get('x-content-type-options')]);
        self::assertStringContainsString('recu.pdf', (string) $response->headers->get('content-disposition'));

        $this->uploadFile($this->path($id).'/attachments', 'photo.png', (string) base64_decode(AttachmentsTest::PNG, true));
        $photo = $this->stringAt($this->json(), 'id');
        $this->sendJson('DELETE', $this->path($id).'/attachments/'.$receiptId);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame(2, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM file'), 'a detached file keeps its bytes');
        $this->getJson($this->path($id).'/attachments');
        self::assertSame([$photo], array_column($this->jsonList(), 'id'));

        $this->postJson($this->path($id).'/attachments/'.$receiptId.'/restore', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, '« Annuler » puts the receipt back');
        $this->getJson($this->path($id).'/attachments');
        self::assertSame([$receiptId, $photo], array_column($this->jsonList(), 'id'), 'where it was among the others');
        $this->postJson($this->path($id).'/attachments/'.$receiptId.'/restore', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, 'a file still attached is left as it is');
        $this->postJson($this->path($id).'/attachments/'.Uuid::v7()->toRfc4122().'/restore', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->sendJson('DELETE', $this->path($id).'/attachments/'.$receiptId);

        $this->postJson($this->path($id).'/record', null);
        $this->uploadFile($this->path($id).'/attachments', 'avoir.pdf', AttachmentsTest::PDF);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, 'a receipt arriving late is still attached');
        $this->sendJson('DELETE', $this->path($id).'/attachments/'.$photo);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'what a recorded expense rests on stays');
        self::assertSame(['expense_not_draft_changed', []], $this->refusedWholeAs(), 'the reason it is said with');
        $this->postJson($this->path($id).'/attachments/'.$receiptId.'/restore', null);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT, 'and nothing taken off a draft comes back onto a recorded one');
        self::assertSame(['expense_not_draft_changed', []], $this->refusedWholeAs(), 'the reason it is said with');
        self::assertContains('expense.attachment_restored', $this->em()->getConnection()->fetchFirstColumn("SELECT action FROM audit_log WHERE entity_type = 'expense'"));
    }

    public function testAReceiptIsNotPutBackOnAnExpenseAlreadyHoldingAsManyAsItMay(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $this->postJson($this->path(), $this->expense());
        $id = $this->stringAt($this->json(), 'id');
        $this->uploadFile($this->path($id).'/attachments', 'premier.pdf', AttachmentsTest::PDF);
        $first = $this->stringAt($this->json(), 'id');
        $this->sendJson('DELETE', $this->path($id).'/attachments/'.$first);
        $max = static::getContainer()->getParameter('app.files.attachments_per_subject');
        for ($i = 0; $i < $max; ++$i) {
            $this->uploadFile($this->path($id).'/attachments', \sprintf('recu-%d.pdf', $i), AttachmentsTest::PDF);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        }

        $this->postJson($this->path($id).'/attachments/'.$first.'/restore', null);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => '', 'reason' => 'too_many_files', 'params' => ['max' => $max]]], $this->refusals(), 'said on the whole request: a restore sends no file');
    }

    /**
     * A draft is deleted the way every record is, through the bin, which refuses one in use and puts it back within the
     * day: a route of its own beside it deleted a model a recurring expense copies, for good.
     */
    public function testADraftIsDeletedOnlyThroughTheBin(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $this->postJson($this->path(), $this->expense());
        $id = $this->stringAt($this->json(), 'id');

        $this->sendJson('DELETE', $this->path($id));

        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED, 'one way to delete: the records\' own');
        $this->getJson($this->path($id));
        self::assertResponseIsSuccessful('the draft is still there');
    }

    public function testADraftGoesToRecentlyDeletedWithItsLinesTaxesAndReceiptsAndComesBackAsItWas(): void
    {
        $this->signedIn(['company.read', 'expense.read', 'expense.write', 'expense.remove']);
        $this->postJson($this->path(), $this->expense(['categoryId' => $this->category('Carburant')]));
        $id = $this->stringAt($this->json(), 'id');
        $this->uploadFile($this->path($id).'/attachments', 'recu.pdf', AttachmentsTest::PDF);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $rows = fn (): array => [
            'expense' => $this->em()->getConnection()->fetchAllAssociative('SELECT * FROM expense WHERE id = ?', [$id]),
            'expense_line' => $this->em()->getConnection()->fetchAllAssociative('SELECT * FROM expense_line WHERE expense_id = ? ORDER BY id', [$id]),
            'expense_line_tax' => $this->em()->getConnection()->fetchAllAssociative('SELECT t.* FROM expense_line_tax t JOIN expense_line l ON l.id = t.line_id WHERE l.expense_id = ? ORDER BY t.id', [$id]),
            'expense_tax' => $this->em()->getConnection()->fetchAllAssociative('SELECT * FROM expense_tax WHERE expense_id = ? ORDER BY id', [$id]),
            'attachment' => $this->em()->getConnection()->fetchAllAssociative("SELECT * FROM attachment WHERE entity_type = 'expense' AND entity_id = ?", [$id]),
        ];
        $before = $rows();
        self::assertCount(1, $before['attachment']);
        self::assertNotSame([], $before['expense_line_tax'], 'its line carries its VAT');

        $this->postJson($this->companyPath().'/record-removals', ['subject' => 'expense', 'ids' => [$id]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $removal = $this->json();
        self::assertSame([['id' => $id, 'label' => 'Gasoil septembre']], $removal['items'], 'a draft reads as what it bought');
        self::assertSame([], array_filter($rows()), 'nothing of the draft is left, its receipt included');
        self::assertSame(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM file'), 'the receipt\'s bytes stay while it may come back');

        $this->postJson($this->companyPath().'/record-removals/'.$this->stringAt($removal, 'id').'/restore', null);

        self::assertResponseIsSuccessful();
        self::assertSame($before, $rows());
        $this->getJson($this->path($id).'/attachments');
        self::assertSame(['recu.pdf'], array_column($this->jsonList(), 'name'));

        $this->postJson($this->path($id).'/record', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->companyPath().'/record-removals', ['subject' => 'expense', 'ids' => [$id]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a recorded expense is in the books, never a draft to delete');
    }

    public function testAVendorNamesTheCategoryItsExpensesUsuallyGoTo(): void
    {
        $this->signedIn(['expense.read', 'expense.write', 'vendor.read', 'vendor.write']);
        $fuel = $this->category('Carburant');
        $vendorPath = $this->companyPath().'/vendors/'.$this->vendor->getId()->toRfc4122();
        $body = ['version' => 1, 'number' => 'FRN-0001', 'name' => 'Sotumag', 'identifiers' => [], 'paymentTermsDays' => 30, 'isActive' => true];

        $this->sendJson('PUT', $vendorPath, [...$body, 'defaultExpenseCategoryId' => '01920000-0000-7000-8000-000000000000']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['propertyPath' => 'defaultExpenseCategoryId', 'reason' => 'unknown_choice', 'params' => []]], $this->refusals());

        $this->sendJson('PUT', $vendorPath, [...$body, 'defaultExpenseCategoryId' => $fuel]);
        self::assertResponseIsSuccessful();
        self::assertSame($fuel, $this->json()['defaultExpenseCategoryId']);
        $this->getJson($this->companyPath().'/expense-options/vendors');
        $vendor = $this->jsonList()[0] ?? null;
        self::assertIsArray($vendor);
        self::assertSame($fuel, $vendor['defaultExpenseCategoryId'] ?? null, 'the picker carries where this vendor\'s expenses go');
    }

    public function testAReaderOnlyReadsAnotherCompanySeesNothingAndASwitchedOffModuleAnswersNotFound(): void
    {
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['expense.read'], 'reader');
        $this->signedIn(['expense.read', 'expense.write', 'company.read', 'company.settings']);
        $this->postJson($this->path(), $this->expense());
        $id = $this->stringAt($this->json(), 'id');
        $this->uploadFile($this->path($id).'/attachments', 'recu.pdf', AttachmentsTest::PDF);
        $attachment = $this->stringAt($this->json(), 'id');

        // Made before the next request: the test client reboots the kernel, and with it the entity manager.
        $globex = $this->createCompany('Globex');
        $their = Expense::create($globex, new ExpenseDetails(new \DateTimeImmutable('2026-09-10'), 'Loyer'), ExpenseAmounts::one('500', 3), null, null, 3, RoundingPoint::PerRateGroup, self::heldNow());
        $this->em()->persist($their);
        $this->em()->flush();
        $theirs = '/api/companies/'.$globex->getId()->toRfc4122().'/expenses';
        $this->getJson($theirs);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $theirId = $their->getId()->toRfc4122();
        foreach (['GET' => $this->path($theirId), 'GET ' => $this->path($theirId).'/attachments'] as $method => $through) {
            $this->sendJson(trim($method), $through);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, "$method another company's expense through this company");
        }
        $this->postJson($this->companyPath().'/record-removals', ['subject' => 'expense', 'ids' => [$theirId]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'another company’s expense deleted through this company');
        $this->postJson($this->path($theirId).'/withholding-operation', ['withholdingOperationCode' => 'RS7_000001']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'another company’s expense classified through this company');
        $this->uploadFile($this->path($theirId).'/attachments', 'recu.pdf', AttachmentsTest::PDF);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a file attached to another company’s expense');

        $this->sendJson('PUT', $this->companyPath().'/modules/recurring_expenses', ['enabled' => false]);
        $this->sendJson('PUT', $this->companyPath().'/modules/expenses', ['enabled' => false]);
        self::assertResponseIsSuccessful();
        foreach (['', '/'.$id, '/'.$id.'/attachments', '/'.$id.'/attachments/'.$attachment.'/content'] as $hidden) {
            $this->getJson($this->path().$hidden);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, "expenses$hidden while the module is off");
        }
        $this->getJson($this->companyPath().'/expense-status-counts');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'the chips\' counts are the module\'s too');
        $this->sendJson('PUT', $this->companyPath().'/modules/expenses', ['enabled' => true]);

        $this->sendJson('POST', '/api/auth/logout');
        $this->login('reader@twes.local', 'password-1234');
        $this->getJson($this->path($id).'/attachments');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $this->path($id).'/attachments/'.$attachment.'/content');
        self::assertResponseIsSuccessful();
        $this->postJson($this->path(), $this->expense());
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson($this->path($id).'/withholding-operation', ['withholdingOperationCode' => 'RS7_000001']);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'a reader does not classify a withholding');
        $this->uploadFile($this->path($id).'/attachments', 'recu.pdf', AttachmentsTest::PDF);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->sendJson('DELETE', $this->path($id).'/attachments/'.$attachment);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testTheListIsAPageSearchedNarrowedAndSortedByTheApi(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $fuel = $this->category('Carburant');
        $rent = $this->category('Loyer');
        // The kernel reboots between requests, so the company this case holds is detached by the time it is needed.
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertInstanceOf(Company::class, $company);
        $other = Vendor::create($company, 'FRN-0002', new VendorProfile('Immobilière du Lac'), self::heldNow());
        $this->em()->persist($other);
        $this->em()->flush();
        $otherId = $other->getId()->toRfc4122();

        $this->postJson($this->path(), $this->expense(['categoryId' => $fuel]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $recorded = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($recorded).'/record', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path(), $this->expense([
            'date' => '2026-09-12',
            'reference' => 'Q-88',
            'description' => 'Loyer du dépôt',
            'vendorId' => $otherId,
            'categoryId' => $rent,
            'lines' => $this->line('900'),
        ]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->getJson($this->path());
        self::assertCount(2, $this->jsonList());
        self::assertSame(2, $this->jsonPage()['totalItems']);

        $this->getJson($this->path().'?itemsPerPage=1');
        self::assertCount(1, $this->jsonList());
        self::assertSame(2, $this->jsonPage()['totalItems']);

        foreach ([
            // The searchable text is the expense's own: what it is for, and the vendor's reference on it.
            'q=loyer' => ['Loyer du dépôt'],
            'q=GASOIL' => ['Gasoil septembre'],
            'q=F-2026-118' => ['Gasoil septembre'],
            'q=zzzz' => [],
            'status=draft' => ['Loyer du dépôt'],
            'status=recorded' => ['Gasoil septembre'],
            'vendorId='.$otherId => ['Loyer du dépôt'],
            'categoryId='.$fuel => ['Gasoil septembre'],
            // The list reads the latest day first, so asking for the oldest is asking for the other end.
            'order[date]=asc' => ['Gasoil septembre', 'Loyer du dépôt'],
            'order[amountGross]=desc&itemsPerPage=1' => ['Loyer du dépôt'],
            'order[vendor]=asc&itemsPerPage=1' => ['Loyer du dépôt'],
        ] as $query => $descriptions) {
            $this->getJson($this->path().'?'.$query);
            self::assertResponseIsSuccessful($query);
            self::assertSame($descriptions, array_column($this->jsonList(), 'description'), $query);
        }

        // A narrowing the API cannot honour is refused rather than quietly dropped, which would answer the whole list
        // to a request that asked for part of it.
        foreach (['status=spent-ish', 'vendorId=not-an-id', 'categoryId=not-an-id'] as $refused) {
            $this->getJson($this->path().'?'.$refused);
            $this->assertFilterRefused($refused);
        }
    }

    /**
     * docs/SPEC.md § 7, 2026-10-06 00:15, row 197: the values of one filter are OR'd, different filters are AND'd, a parent
     * category includes the ones under it, and the day and the amount are intervals with each end inclusive.
     */
    public function testEveryFilterOfTheListCombines(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $vehicle = $this->category('Véhicule');
        $fuel = $this->category('Carburant', $vehicle);
        $rent = $this->category('Loyer');
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertInstanceOf(Company::class, $company);
        $other = Vendor::create($company, 'FRN-0002', new VendorProfile('Immobilière du Lac'), self::heldNow());
        $this->em()->persist($other);
        $this->em()->flush();
        $otherId = $other->getId()->toRfc4122();
        // 1 190 taxes included, paid by transfer: the preset withholds 1 %.
        $this->paid(['categoryId' => $fuel, 'lines' => $this->line('1000')], 'transfer', null);
        // 11.900, paid in cash, nothing withheld; filed under the parent category itself.
        $this->paid(['date' => '2026-08-05', 'description' => 'Péage', 'reference' => null, 'categoryId' => $vehicle, 'lines' => $this->line('10')], 'cash', '0');
        // 119, still a draft, another vendor.
        $this->postJson($this->path(), $this->expense(['date' => '2026-09-20', 'reference' => null, 'description' => 'Loyer du dépôt', 'vendorId' => $otherId, 'categoryId' => $rent, 'lines' => $this->line('100')]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        foreach ([
            'status[]=draft&status[]=paid' => ['Loyer du dépôt', 'Gasoil septembre', 'Péage'],
            'status=paid' => ['Gasoil septembre', 'Péage'],
            'paymentMethod[]=cash' => ['Péage'],
            'paymentMethod[]=cash&paymentMethod[]=transfer' => ['Gasoil septembre', 'Péage'],
            'withheld=yes' => ['Gasoil septembre'],
            'withheld=no' => ['Loyer du dépôt', 'Péage'],
            'vendorId[]='.$otherId => ['Loyer du dépôt'],
            'categoryId[]='.$vehicle => ['Gasoil septembre', 'Péage'],
            'categoryId[]='.$fuel => ['Gasoil septembre'],
            'categoryId[]='.$rent.'&categoryId[]='.$fuel => ['Loyer du dépôt', 'Gasoil septembre'],
            'date[from]=2026-09-01' => ['Loyer du dépôt', 'Gasoil septembre'],
            'date[to]=2026-09-10' => ['Gasoil septembre', 'Péage'],
            'date[from]=2026-09-10&date[to]=2026-09-10' => ['Gasoil septembre'],
            'amountGross[min]=119' => ['Loyer du dépôt', 'Gasoil septembre'],
            'amountGross[max]=119' => ['Loyer du dépôt', 'Péage'],
            'status[]=paid&categoryId[]='.$vehicle.'&withheld=no' => ['Péage'],
        ] as $query => $descriptions) {
            $this->getJson($this->path().'?'.$query);
            self::assertResponseIsSuccessful($query);
            self::assertSame($descriptions, array_column($this->jsonList(), 'description'), $query);

            // Each status chip counts what its filter would list under the same narrowing.
            $narrowing = implode('&', array_filter(explode('&', $query), static fn (string $part): bool => !str_starts_with($part, 'status')));
            $this->getJson($this->companyPath().'/expense-status-counts?'.$narrowing);
            self::assertResponseIsSuccessful($narrowing);
            $statuses = $this->json()['statuses'];
            self::assertIsArray($statuses);
            foreach (['draft', 'recorded', 'paid', 'late'] as $status) {
                $this->getJson($this->path().'?'.ltrim($narrowing.'&status='.$status, '&'));
                self::assertSame($this->jsonPage()['totalItems'], $statuses[$status], $narrowing.' '.$status);
            }
        }

        foreach (['withheld=maybe', 'paymentMethod[]=barter', 'date[from]=2026-13-01', 'date[from]=2026-09-10&date[to]=2026-09-01', 'amountGross[min]=abc', 'categoryId[]=not-an-id', 'vendorId[]=not-an-id'] as $refused) {
            $this->getJson($this->path().'?'.$refused);
            $this->assertFilterRefused($refused);
        }
    }

    /** docs/SPEC.md § 7, 2026-09-26: each status chip of « Dépenses » says how many it would list. */
    public function testEachStatusChipCountsWhatItsFilterWouldList(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $fuel = $this->category('Carburant');
        $rent = $this->category('Loyer');
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertInstanceOf(Company::class, $company);
        $other = Vendor::create($company, 'FRN-0002', new VendorProfile('Immobilière du Lac'), self::heldNow());
        $this->em()->persist($other);
        $this->em()->flush();
        $otherId = $other->getId()->toRfc4122();
        $this->postJson($this->path(), $this->expense(['categoryId' => $fuel]));
        $this->postJson($this->path($this->stringAt($this->json(), 'id')).'/record', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path(), $this->expense(['description' => 'Loyer du dépôt', 'vendorId' => $otherId, 'categoryId' => $rent]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->getJson($this->companyPath().'/expense-status-counts');
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->json()['all']);
        self::assertSame(['draft' => 1, 'recorded' => 1, 'paid' => 0, 'late' => 1], $this->json()['statuses']);

        foreach (['', 'q=loyer', 'vendorId='.$otherId, 'categoryId='.$fuel] as $filters) {
            $this->getJson($this->companyPath().'/expense-status-counts?'.$filters);
            self::assertResponseIsSuccessful($filters);
            $counts = $this->json();
            $statuses = $counts['statuses'];
            self::assertIsArray($statuses);
            $this->getJson($this->path().'?'.$filters);
            self::assertSame($this->jsonPage()['totalItems'], $counts['all'], $filters);
            foreach (['draft', 'recorded', 'paid', 'late'] as $status) {
                $this->getJson($this->path().'?'.ltrim($filters.'&status='.$status, '&'));
                self::assertSame($this->jsonPage()['totalItems'], $statuses[$status], $filters.' '.$status);
            }
        }

        $this->getJson($this->companyPath().'/expense-status-counts?vendorId=not-an-id');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, 'a narrowing it cannot honour is refused');
        $this->getJson($this->companyPath().'/expense-status-counts?amountGross%5Bmin%5D=abc');
        self::assertSame(['filter_refused', []], $this->refusalOf('amountGross[min]'), 'as the list it counts for says it');
    }

    public function testStatusCountsAreAReadersOnlyAndNotAnotherCompanys(): void
    {
        $this->signedIn(['vendor.read']);
        $this->getJson($this->companyPath().'/expense-status-counts');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $globex = $this->createCompany('Globex');
        $this->getJson('/api/companies/'.$globex->getId()->toRfc4122().'/expense-status-counts');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * « Dupliquer » gives a new draft dated today carrying what was typed and none of what the bill that came gave: its
     * reference, its payment, its entry in the books. A vendor merged away since is named by the one kept, which the
     * books would otherwise refuse when the copy is recorded.
     */
    public function testDuplicatingAnExpenseGivesANewDraftDatedTodayCarryingWhatWasTyped(): void
    {
        // Made before the first request, which reboots the kernel and leaves the company detached.
        $kept = Vendor::create($this->company, 'FRN-0002', new VendorProfile('Sotumag SA'), self::heldNow());
        $this->em()->persist($kept);
        $this->em()->flush();
        $this->signedIn(['expense.read', 'expense.write']);
        $category = $this->category('Carburant');
        $this->postJson($this->path(), $this->expense(['categoryId' => $category, 'notes' => 'Plein du camion', 'lines' => [...$this->line('100.005'), ...$this->line('20.000', false)]]));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $original = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($original).'/record', null);
        self::assertResponseIsSuccessful();
        $this->postJson($this->path($original).'/pay', ['paymentMethod' => 'cash', 'paidOn' => self::dayOf($this->company)]);
        self::assertResponseIsSuccessful();
        $paid = $this->json();
        $this->em()->getConnection()->executeStatement('UPDATE vendor SET is_active = false, merged_into_id = ? WHERE id = ?', [$kept->getId()->toRfc4122(), $this->vendor->getId()->toRfc4122()]);

        $this->postJson($this->path($original).'/duplicate', null);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $copy = $this->json();
        $copyId = $this->stringAt($copy, 'id');
        self::assertSame(['draft', self::dayOf($this->company), null, null, null], [$copy['status'], $copy['date'], $copy['reference'], $copy['paymentMethod'], $copy['paidOn']]);
        self::assertSame([$kept->getId()->toRfc4122(), $category, 'Gasoil septembre', 'Plein du camion'], [$copy['vendorId'], $copy['categoryId'], $copy['description'], $copy['notes'] ?? null], 'the vendor merged away is named by the one kept');
        foreach (['lines', 'amountNet', 'taxAmount', 'amountGross'] as $field) {
            self::assertSame($paid[$field], $copy[$field], $field.' is copied');
        }
        self::assertEquals(1, $this->em()->getConnection()->fetchOne("SELECT count(*) FROM audit_log WHERE action = 'expense.created' AND entity_id = ? AND changes->>'duplicateOfExpenseId' = ?", [$copyId, $original]), 'audited as made from the expense copied');
        $this->postJson($this->path($copyId).'/record', null);
        self::assertResponseIsSuccessful('the copy can be recorded: it names no vendor merged away');
        $this->getJson($this->path($original));
        self::assertSame(['paid', $this->vendor->getId()->toRfc4122()], [$this->json()['status'], $this->json()['vendorId']], 'the original is untouched');

        $this->postJson($this->path('0192c3a4-0000-7000-8000-000000000000').'/duplicate', null);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * An amount a bill printed is that bill's rounding of its own rates: the copy takes it while the rates it came from
     * stand, and works it out again once one of them moved, its own or a levy's inside its base.
     */
    public function testACopyWorksOutAgainAnAmountPrintedAtARateRevisedSince(): void
    {
        $this->signedIn(['expense.read', 'expense.write']);
        $vat = $this->taxId('TVA19');
        $fodec = $this->taxId('FODEC');
        $made = function (array $taxes, string $printed): string {
            $this->postJson($this->path(), $this->expense(['lines' => [['amountNet' => '100.000', 'taxComponentIds' => $taxes]], 'printedTaxes' => [['code' => 'TVA19', 'amount' => $printed]]]));
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

            return $this->stringAt($this->json(), 'id');
        };
        $alone = $made([$vat], '19.001');
        $withLevy = $made([$vat, $fodec], '19.191');
        $copied = function (string $id): array {
            $this->postJson($this->path($id).'/duplicate', null);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
            $copy = $this->json();

            return [$copy['printedTaxes'], $copy['taxAmount']];
        };

        self::assertSame([[['code' => 'TVA19', 'amount' => '19.001']], '19.001'], $copied($alone), 'the rate stands: the printed amount is carried');
        self::assertSame([[['code' => 'TVA19', 'amount' => '19.191']], '20.191'], $copied($withLevy));

        $this->em()->getConnection()->executeStatement('UPDATE tax_component SET rate = 2 WHERE id = ?', [$fodec]);
        self::assertSame([[['code' => 'TVA19', 'amount' => '19.001']], '19.001'], $copied($alone), 'no levy in this one');
        self::assertSame([[], '21.380'], $copied($withLevy), 'the VAT is taken on another base: 19 % of 102.000');

        $this->em()->getConnection()->executeStatement('UPDATE tax_component SET rate = 20 WHERE id = ?', [$vat]);
        self::assertSame([[], '20.000'], $copied($alone), 'worked out at the rate as it now is');
    }

    /**
     * An expense drafted, recorded and paid, which is what sets its way of paying and what was withheld.
     *
     * @param array<string, mixed> $expense
     */
    private function paid(array $expense, string $method, ?string $rate): void
    {
        $this->postJson($this->path(), $this->expense($expense));
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->path($id).'/record', null);
        self::assertResponseIsSuccessful();
        $today = self::dayAsDate($this->company);
        $this->postJson($this->path($id).'/pay', ['paymentMethod' => $method, 'paidOn' => $today->format('Y-m-d')] + (null === $rate ? [] : ['withholdingRate' => $rate]));
        self::assertResponseIsSuccessful();
    }

    /** @return list<string> the fields the last change of this kind is recorded with */
    private function fieldsOf(string $action): array
    {
        $changes = $this->em()->getConnection()->fetchOne('SELECT changes::text FROM audit_log WHERE action = ? ORDER BY at DESC LIMIT 1', [$action]);
        self::assertIsString($changes, $action);
        $read = json_decode($changes, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($read);
        /** @var list<string> $fields */
        $fields = $read['fields'] ?? [];

        return $fields;
    }

    private function category(string $name, ?string $parentId = null): string
    {
        $this->postJson($this->companyPath().'/expense-categories', ['name' => $name, 'parentId' => $parentId, 'isActive' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $name);

        return $this->stringAt($this->json(), 'id');
    }

    private function taxId(string $code): string
    {
        $id = $this->em()->getConnection()->fetchOne('SELECT id FROM tax_component WHERE company_id = ? AND code = ?', [$this->company->getId()->toRfc4122(), $code]);
        self::assertIsString($id, $code);

        return $id;
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function expense(array $changes = []): array
    {
        return [...[
            'date' => '2026-09-10',
            'reference' => 'F-2026-118',
            'description' => 'Gasoil septembre',
            'vendorId' => $this->vendor->getId()->toRfc4122(),
            'categoryId' => null,
            'lines' => $this->line('100.005'),
            'notes' => null,
        ], ...$changes];
    }

    /**
     * A bill of one line at the standard rate, or at none.
     *
     * @return list<array{amountNet: string, taxComponentIds: list<string>}>
     */
    private function line(string $net, bool $taxed = true): array
    {
        return [['amountNet' => $net, 'taxComponentIds' => $taxed ? [$this->taxId('TVA19')] : []]];
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('buyer@twes.local', 'password-1234', $this->company, $permissions, 'member');
        $this->login('buyer@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }

    private function versionOf(string $expenseId): int
    {
        $version = $this->em()->getConnection()->fetchOne('SELECT version FROM expense WHERE id = ?', [$expenseId]);
        self::assertIsInt($version);

        return $version;
    }

    private function path(?string $expenseId = null): string
    {
        return $this->companyPath().'/expenses'.(null === $expenseId ? '' : '/'.$expenseId);
    }
}
