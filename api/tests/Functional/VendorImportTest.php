<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Module\Expenses\Domain\Model\ExpenseCategory;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Settings\Application\PhoneSettings;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Shared\Domain\ValueObject\CheckMark;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\MarkingFiscalPresets;
use Symfony\Component\HttpFoundation\Response;

/**
 * Vendors imported from a file, the third subject after customers and products (docs/SPEC.md § 8 row 59). A vendor
 * names its usual expense category by name, as the file names a unit by its code and a category by its name.
 */
final class VendorImportTest extends ApiTestCase
{
    private const string MATRICULE = '1234567A/B/M/000';
    private const string HEADER = 'number,name,legal_name,matricule_fiscal,email,iban,bic,payment_terms_days,expense_category,active';

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->company = $this->createCompany('Quincaillerie');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->em()->persist(ExpenseCategory::create($this->company, 'Fournitures', null, self::heldNow()));
        $this->em()->flush();
    }

    public function testAnImportCreatesEveryRowUnderTheRulesOfTheVendorForm(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);

        $this->import($this->twoVendors());

        self::assertResponseIsSuccessful();
        self::assertSame(['committed' => true, 'created' => [2, 3], 'updated' => [], 'unchanged' => [], 'rejected' => [], 'changes' => [], 'notes' => [], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        $supplier = $this->vendor('FRN-0001');
        self::assertSame('Aciers du Sud', $supplier->getProfile()->name);
        self::assertSame('Aciers du Sud SARL', $supplier->getProfile()->legalName);
        self::assertSame(['matricule_fiscal' => self::MATRICULE], $supplier->getProfile()->identifiers);
        self::assertSame('TN5910006035183598478831', $supplier->getProfile()->iban);
        self::assertSame(30, $supplier->getProfile()->paymentTermsDays);
        self::assertSame('Fournitures', $this->categoryName($supplier));
        self::assertFalse($supplier->isActive());
        $other = $this->vendor('FRN-0002');
        self::assertSame('Outillage Pro', $other->getProfile()->name);
        self::assertTrue($other->isActive());
        self::assertNull($other->getProfile()->defaultExpenseCategoryId);
    }

    public function testEveryRejectedRowCarriesACodeAndItsParameters(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);

        $this->import(
            "number,name,matricule_fiscal,payment_terms_days,expense_category,active\n"
            .',Sans numéro,'.self::MATRICULE.",,,\n"
            .'FRN-0003,Délais,'.self::MATRICULE.",bientôt,,\n"
            .'FRN-0004,Rubrique,'.self::MATRICULE.",,Inconnue,\n"
            .'FRN-0005,Actif,'.self::MATRICULE.",,,peut-être\n"
            .'FRN-0003,Double,'.self::MATRICULE.",,,\n",
            dryRun: true,
        );

        self::assertResponseIsSuccessful();
        $rejected = array_map(
            static fn (mixed $row): array => \is_array($row) ? [$row['line'] ?? null, $row['column'] ?? null, $row['code'] ?? null, $row['params'] ?? null] : [],
            $this->arrayAt($this->json(), 'rejected'),
        );
        self::assertSame([
            [2, 'number', 'value_required', []],
            [3, 'payment_terms_days', 'not_a_whole_number', []],
            [4, 'expense_category', 'unknown_expense_category', ['name' => 'Inconnue']],
            [5, 'active', 'not_yes_or_no', []],
            [6, 'number', 'duplicate_in_file', ['line' => 3]],
        ], $rejected);
    }

    /** A refused row says every fault it holds at once, in the order of its columns (docs/SPEC.md § 7, 2026-10-09 10:40, ruling 9). */
    public function testARefusedRowListsEveryFaultAtOnce(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);

        $this->import("number,name,email,iban,payment_terms_days,expense_category,active\nFRN-0020,Tout faux,pas-un-courriel,TN00 1234,bientôt,Inconnue,peut-être\n", dryRun: true);

        self::assertResponseIsSuccessful();
        $rejected = array_map(
            static fn (mixed $row): array => \is_array($row) ? [$row['line'] ?? null, $row['column'] ?? null, $row['code'] ?? null] : [],
            $this->arrayAt($this->json(), 'rejected'),
        );
        self::assertSame([
            [2, 'email', 'invalid_email'],
            [2, 'iban', 'invalid_iban'],
            [2, 'payment_terms_days', 'not_a_whole_number'],
            [2, 'expense_category', 'unknown_expense_category'],
            [2, 'active', 'not_yes_or_no'],
        ], $rejected);
    }

    /** An upsert says per vendor what changes, old to new, and counts apart the rows that change nothing (ruling 5). */
    public function testAnUpsertSaysWhatChangesAndWhatDoesNot(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);
        $this->import("number,name,email,payment_terms_days\nFRN-0001,Aciers du Sud,compta@aciers.tn,30\nFRN-0002,Sotumag,,\n");
        self::assertResponseIsSuccessful();

        $this->import("number,name,email,payment_terms_days\nFRN-0001,Aciers du Sud,achats@aciers.tn,60\nFRN-0002,Sotumag,,\n", 'upsert', dryRun: true);

        self::assertResponseIsSuccessful();
        self::assertSame([[2], [3]], [$this->json()['updated'], $this->json()['unchanged']]);
        self::assertSame([
            ['line' => 2, 'column' => 'email', 'before' => 'compta@aciers.tn', 'after' => 'achats@aciers.tn'],
            ['line' => 2, 'column' => 'payment_terms_days', 'before' => '30', 'after' => '60'],
        ], $this->json()['changes']);
    }

    /**
     * A file is held to the vendor form's own rules for what the domain does not check: bank details, contact details,
     * the country and every length. A country the column cannot hold was a server error on the preview. A doubtful
     * identifier, contact or bank detail is set aside rather than losing the row (docs/SPEC.md § 7, 2026-10-22 18:09):
     * the vendor is written without it and the report says so on that cell; what is not one (a website, a country, a
     * note too long) still refuses the row.
     */
    public function testAFileIsHeldToTheFormsRulesForBankAndContactDetails(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);

        $this->import(
            "number,name,email,phone,website,country_code,iban,bic,notes\n"
            ."FRN-0010,Courriel,pas-un-courriel,,,,,,\n"
            ."FRN-0011,Téléphone,,appeler le standard,,,,,\n"
            ."FRN-0012,Site,,,pas un site,,,,\n"
            ."FRN-0013,Pays,,,,Tunisie,,,\n"
            ."FRN-0014,Compte,,,,,TN00 1234,,\n"
            ."FRN-0015,Banque,,,,,,PASUNBIC,\n"
            .'FRN-0016,Notes,,,,,,,'.str_repeat('x', 5001)."\n"
            ."FRN-0017,Minuscules,compta@aciers.tn,+216 71 000 000,https://aciers.tn,tn,,,\n",
            dryRun: true,
        );

        self::assertResponseIsSuccessful();
        $rejected = array_map(
            static fn (mixed $row): array => \is_array($row) ? [$row['line'] ?? null, $row['column'] ?? null, $row['code'] ?? null, $row['params'] ?? null] : [],
            $this->arrayAt($this->json(), 'rejected'),
        );
        self::assertSame([
            [4, 'website', 'invalid_website', []],
            [5, 'country_code', 'invalid_country', []],
            [8, 'notes', 'invalid_text', ['max' => 5000]],
        ], $rejected);
        self::assertSame([2, 3, 6, 7, 9], $this->arrayAt($this->json(), 'created'), 'a country written in small letters is the same country');
        self::assertSame([
            ['line' => 2, 'column' => 'email', 'code' => 'set_aside', 'params' => ['value' => 'pas-un-courriel', 'reason' => 'invalid_email']],
            ['line' => 3, 'column' => 'phone', 'code' => 'set_aside', 'params' => ['value' => 'appeler le standard', 'reason' => 'invalid_phone']],
            ['line' => 6, 'column' => 'iban', 'code' => 'set_aside', 'params' => ['value' => 'TN00 1234', 'reason' => 'invalid_iban']],
            ['line' => 7, 'column' => 'bic', 'code' => 'set_aside', 'params' => ['value' => 'PASUNBIC', 'reason' => 'invalid_bic']],
        ], $this->json()['notes']);
    }

    /**
     * The vendor a mistyped IBAN came with is written, its IBAN left empty and itself marked « À vérifier » with what
     * the file held and why, in the importing person's language; the rows naming it in a later file then find it.
     */
    public function testAVendorWithAMistypedIbanIsWrittenWithoutItAndMarkedToCheck(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);

        $this->import('number,name,iban,to_check
FRN-0020,Quincaillerie Ben Salah,TN59 1000 6035 1835 9847 8832,Rappeler le comptable
');

        self::assertResponseIsSuccessful();
        self::assertSame([2], $this->arrayAt($this->json(), 'created'));
        $vendor = $this->vendor('FRN-0020');
        self::assertNull($vendor->getProfile()->iban, 'nothing invalid is stored');
        $mark = $vendor->getCheckMark();
        self::assertTrue($mark->marked);
        self::assertSame("Rappeler le comptable\nIBAN du fichier\u{a0}: «\u{a0}TN59 1000 6035 1835 9847 8832\u{a0}», mis de côté\u{a0}: sa forme ou sa clé de contrôle est fausse.", $mark->note);
    }

    /** A bare RIB where the file asks an IBAN is the IBAN TN59 spells before it, kept so and not marked. */
    public function testABareRibInTheIbanColumnIsKeptAsTheIbanItSpells(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);

        $this->import("number,name,iban\nFRN-0021,Banque du coin,10 006 035 1835984788 31\n");

        self::assertResponseIsSuccessful();
        self::assertSame([2], $this->arrayAt($this->json(), 'created'));
        self::assertSame([], $this->json()['notes']);
        $vendor = $this->vendor('FRN-0021');
        self::assertSame('TN5910006035183598478831', $vendor->getProfile()->iban);
        self::assertFalse($vendor->getCheckMark()->marked);
    }

    /** Updating a vendor, a doubtful cell leaves what the vendor held, and the mark adds to the note already there. */
    public function testAnUpdateSettingADoubtfulCellAsideKeepsWhatTheVendorHeld(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);
        $this->import("number,name,email,to_check\nFRN-0022,Aciers,compta@aciers.tn,Vérifier l'adresse\n");
        self::assertResponseIsSuccessful();

        $this->import("number,name,email\nFRN-0022,Aciers,compta(at)aciers.tn\n", mode: 'upsert');

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->arrayAt($this->json(), 'rejected'));
        $this->em()->clear();
        $vendor = $this->vendor('FRN-0022');
        self::assertSame('compta@aciers.tn', $vendor->getProfile()->email);
        self::assertSame("Vérifier l'adresse\nAdresse e-mail du fichier\u{a0}: «\u{a0}compta(at)aciers.tn\u{a0}», mis de côté\u{a0}: ce n’est pas une adresse e-mail.", $vendor->getCheckMark()->note);
    }

    /**
     * A vendor is not required to carry a registration number — the preset requires one of a company and of a business
     * CUSTOMER, not of a supplier — but one written down must have the preset's shape. One that has not is set aside
     * under the preset's own stable code, rather than a message only an English reader understands, and the vendor is
     * written without it (docs/SPEC.md § 7, 2026-10-22 18:09).
     */
    public function testAMisshapenRegistrationNumberIsSetAsideUnderThePresetsOwnCode(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);

        $this->import("number,name,matricule_fiscal\nFRN-0006,Sans matricule,\nFRN-0007,Matricule tordu,pas-un-matricule\n");

        self::assertResponseIsSuccessful();
        self::assertSame([2, 3], $this->arrayAt($this->json(), 'created'), 'a vendor without one is accepted');
        self::assertSame([], $this->arrayAt($this->json(), 'rejected'));
        self::assertSame(
            [['line' => 3, 'column' => 'matricule_fiscal', 'code' => 'set_aside', 'params' => ['value' => 'pas-un-matricule', 'reason' => 'identifier_part', 'identifier' => 'matricule_fiscal', 'example' => '1234567A/B/M/000', 'part' => 'number']]],
            $this->json()['notes'],
        );
        $vendor = $this->vendor('FRN-0007');
        self::assertSame([], array_filter($vendor->getProfile()->identifiers), 'nothing invalid is stored');
        self::assertSame("Matricule fiscal du fichier\u{a0}: «\u{a0}pas-un-matricule\u{a0}», mis de côté\u{a0}: sa forme ne correspond pas (exemple\u{a0}: 1234567A/B/M/000).", $vendor->getCheckMark()->note);
    }

    /**
     * A letter the preset only marks keeps the number and says so on its cell, on a new vendor and on one a file
     * updates, as a customer's does (docs/SPEC.md § 7, 2026-11-18 11:25, B75); the number it already holds is not
     * said again.
     */
    public function testAMatriculeKeptWithALetterThePresetOnlyMarksIsSaidOnItsCell(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);
        // A fresh kernel, kept across the requests, whose presets mark the VAT code's letter.
        $this->client->getKernel()->shutdown();
        $this->client->getKernel()->boot();
        $this->client->disableReboot();
        static::getContainer()->set(FiscalPresets::class, MarkingFiscalPresets::of(['vat_code']));

        $this->import("number,name,matricule_fiscal\nFRN-0050,Atelier Marqué,1234567A/F/M/000\nFRN-0051,Atelier Juste,1234567A/A/M/000\n");
        self::assertResponseIsSuccessful();
        self::assertSame([
            ['line' => 2, 'column' => 'matricule_fiscal', 'code' => 'identifier_kept_to_check', 'params' => ['value' => '1234567A/F/M/000']],
        ], $this->json()['notes']);
        self::assertTrue($this->vendor('FRN-0050')->getCheckMark()->marked);
        self::assertFalse($this->vendor('FRN-0051')->getCheckMark()->marked, 'a letter of its set marks nothing');

        $this->import("number,name,matricule_fiscal\nFRN-0050,Atelier Marqué,1234567A/F/M/000\nFRN-0051,Atelier Juste,7654321A/F/M/000\n", mode: 'upsert');
        self::assertResponseIsSuccessful();
        self::assertSame([
            ['line' => 3, 'column' => 'matricule_fiscal', 'code' => 'identifier_kept_to_check', 'params' => ['value' => '7654321A/F/M/000']],
        ], $this->json()['notes'], 'only the number that changed is said');
        self::assertSame(['matricule_fiscal' => '7654321A/F/M/000'], $this->vendor('FRN-0051')->getProfile()->identifiers);
        self::assertTrue($this->vendor('FRN-0051')->getCheckMark()->marked);
    }

    public function testCreateModeRefusesAKnownNumberAndUpsertFillsInOnlyTheCellsTheRowHas(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);
        $this->import($this->twoVendors());
        self::assertResponseIsSuccessful();
        $second = "number,name,email\nFRN-0001,Aciers du Sud SA,\n";

        $this->import($second, dryRun: true);
        $refused = $this->arrayAt($this->json(), 'rejected');
        self::assertIsArray($refused[0] ?? null);
        self::assertSame('already_exists', $refused[0]['code'] ?? null);

        $this->import($second, mode: 'upsert');

        self::assertResponseIsSuccessful();
        self::assertSame(['committed' => true, 'created' => [], 'updated' => [2], 'unchanged' => [], 'rejected' => [], 'changes' => [['line' => 2, 'column' => 'name', 'before' => 'Aciers du Sud', 'after' => 'Aciers du Sud SA']], 'notes' => [], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        $this->em()->clear();
        $updated = $this->vendor('FRN-0001');
        self::assertSame('Aciers du Sud SA', $updated->getProfile()->name);
        self::assertSame('compta@aciers.tn', $updated->getProfile()->email, 'a blank cell keeps what is there');
        self::assertSame(30, $updated->getProfile()->paymentTermsDays, 'a column the file lacks keeps what is there');
        self::assertSame('Fournitures', $this->categoryName($updated));
    }

    public function testWhatTheExportWritesTheImportTakesBackWithTheUsualExpenseCategoryArchivedSince(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write', 'expense.read']);
        $this->import($this->twoVendors());
        self::assertResponseIsSuccessful();
        $category = $this->em()->getRepository(ExpenseCategory::class)->findOneBy(['name' => 'Fournitures']);
        self::assertInstanceOf(ExpenseCategory::class, $category);
        $category->revise('Fournitures', null, false, self::heldNow());
        $this->em()->flush();

        $this->client->request('GET', $this->companyPath().'/exports/vendors.csv');
        self::assertResponseIsSuccessful();
        $exported = $this->client->getInternalResponse()->getContent();
        $lines = array_values(array_filter(explode("\n", $exported), static fn (string $line): bool => '' !== trim($line)));
        $header = array_map(strval(...), str_getcsv(ltrim($lines[0], "\xEF\xBB\xBF"), escape: ''));
        $rows = array_column(array_map(static fn (string $line): array => array_combine($header, str_getcsv($line, escape: '')), \array_slice($lines, 1)), null, 'number');
        self::assertSame(['Fournitures', ''], [$rows['FRN-0001']['expense_category'] ?? null, $rows['FRN-0002']['expense_category'] ?? null]);

        // The vendor's own category is kept under its name though it is archived now, as the vendor form keeps it.
        $this->import($exported, mode: 'upsert');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json()['rejected'] ?? null);
        $this->em()->clear();
        self::assertSame('Fournitures', $this->categoryName($this->vendor('FRN-0001')));

        // Another vendor cannot be given an archived category by its name.
        $this->import("number,name,expense_category\nFRN-0002,Outillage Pro,Fournitures\n", mode: 'upsert');
        $refused = $this->arrayAt($this->json(), 'rejected');
        self::assertIsArray($refused[0] ?? null);
        self::assertSame('unknown_expense_category', $refused[0]['code'] ?? null);
    }

    public function testTheFileNamesNoExpenseCategoryToWhoeverMayNotReadThem(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);
        $this->import($this->twoVendors());
        self::assertResponseIsSuccessful();

        $this->client->request('GET', $this->companyPath().'/exports/vendors.csv');
        self::assertResponseIsSuccessful();
        $exported = $this->client->getInternalResponse()->getContent();
        self::assertStringNotContainsString('Fournitures', $exported);

        // The empty cell keeps what the vendor has, so the file still comes back whole.
        $this->import($exported, mode: 'upsert');
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertSame('Fournitures', $this->categoryName($this->vendor('FRN-0001')));
    }

    public function testSomebodyWhoCannotWriteVendorsIsAnsweredAsAStranger(): void
    {
        $this->signedIn(['vendor.read']);

        $this->import($this->twoVendors(), dryRun: true);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    private function twoVendors(): string
    {
        return self::HEADER
            ."\nFRN-0001,Aciers du Sud,Aciers du Sud SARL,".self::MATRICULE.',compta@aciers.tn,TN5910006035183598478831,BIATTNTT,30,Fournitures,non'
            ."\nFRN-0002,Outillage Pro,,".self::MATRICULE.",,,,,,\n";
    }

    /**
     * A vendor stored before a rule keeps what a file leaves alone: a stored value today's rule refuses is refused only
     * once it changes (row 208, 2026-10-27 17:51, which replaces holding the whole record to the rule).
     */
    public function testAFileUpdatingAVendorStoredBeforeARuleLeavesWhatItDoesNotWrite(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);
        $this->import("number,name,email\nFRN-0100,Sotumag,achats@sotumag.tn\n");
        self::assertResponseIsSuccessful();
        $this->em()->getConnection()->executeStatement("UPDATE vendor SET email = 'achats@' WHERE number = 'FRN-0100'");

        $this->import("number,name\nFRN-0100,Sotumag Group\n", mode: 'upsert', dryRun: true);

        self::assertResponseIsSuccessful();
        self::assertSame([[], [2]], [$this->arrayAt($this->json(), 'rejected'), $this->arrayAt($this->json(), 'updated')]);
    }

    /**
     * A note in « to_check » marks the vendor with it and a blank cell keeps the mark; « name_doubtful » puts the name in
     * doubt with a yes, takes the doubt away with a no and leaves it with a blank; a note past its maximum is the cell's
     * refusal.
     */
    public function testAFileMarksAVendorToCheckAndPutsItsNameInDoubt(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);

        $this->import("number,name,to_check\nFRN-0009,Sotupa,".str_repeat('a', CheckMark::NOTE_MAX + 1)."\n", dryRun: true);
        $rejected = $this->json()['rejected'] ?? null;
        self::assertIsArray($rejected);
        self::assertSame([[2, 'to_check', 'invalid_text', ['max' => CheckMark::NOTE_MAX]]], array_map(static fn (mixed $row): array => \is_array($row) ? [$row['line'] ?? null, $row['column'] ?? null, $row['code'] ?? null, $row['params'] ?? null] : [], $rejected));

        $this->import("number,name,to_check,name_doubtful\nFRN-0009,Sotupa,RIB à demander,oui\n");
        self::assertResponseIsSuccessful();
        $vendor = $this->vendor('FRN-0009');
        self::assertEquals([new CheckMark(true, 'RIB à demander'), true], [$vendor->getCheckMark(), $vendor->isNameDoubtful()]);

        $this->import("number,name,to_check,name_doubtful\nFRN-0009,Sotupa,,\n", mode: 'upsert');
        self::assertSame([[], [2]], [$this->json()['updated'] ?? null, $this->json()['unchanged'] ?? null], 'blank cells keep the mark and the doubt');
        $this->import("number,name,name_doubtful\nFRN-0009,Sotupa,non\n", mode: 'upsert');
        $this->em()->clear();
        $vendor = $this->vendor('FRN-0009');
        self::assertEquals([new CheckMark(true, 'RIB à demander'), false], [$vendor->getCheckMark(), $vendor->isNameDoubtful()], 'a no takes the doubt away and leaves the mark');
    }

    /** Under « Garder et marquer À vérifier », a number outside the ones handed out is kept, and the report says so. */
    public function testAPhoneOutsideTheNumbersHandedOutIsKeptAndSaid(): void
    {
        $this->signedIn(['vendor.read', 'vendor.write']);
        $this->em()->persist(new Setting(SettingAddress::platform(), PhoneSettings::OUTSIDE_RANGES, PhoneSettings::KEEP, self::heldNow()));
        $this->em()->flush();

        $this->import("number,name,phone\nFRN-0030,Aciers du Sud,11 111 112\nFRN-0031,Aciers du Nord,71 900 868\n");

        self::assertResponseIsSuccessful();
        self::assertSame([
            ['line' => 2, 'column' => 'phone', 'code' => 'phone_kept_to_check', 'params' => ['value' => '11 111 112']],
        ], $this->json()['notes']);
        self::assertSame('+21611111112', $this->vendor('FRN-0030')->getProfile()->phone);
        self::assertTrue($this->vendor('FRN-0030')->getCheckMark()->marked);
    }

    private function import(string $contents, string $mode = 'create', bool $dryRun = false, string $name = 'vendors.csv'): void
    {
        $this->uploadFile($this->companyPath().'/imports/vendors', $name, $contents, 'file', ['mode' => $mode, 'dryRun' => $dryRun ? '1' : '0']);
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('buyer@twes.local', 'password-1234', $this->company, $permissions, 'member');
        $this->login('buyer@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        // A vendor's bank details are on the step-up list; VendorBankDetailsStepUpTest is about that.
        $this->stepUp('password-1234');
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }

    private function vendor(string $number): Vendor
    {
        $vendor = $this->em()->getRepository(Vendor::class)->findOneBy(['number' => $number]);
        self::assertInstanceOf(Vendor::class, $vendor);

        return $vendor;
    }

    private function categoryName(Vendor $vendor): ?string
    {
        $id = $vendor->getProfile()->defaultExpenseCategoryId;
        if (null === $id) {
            return null;
        }
        $category = $this->em()->getRepository(ExpenseCategory::class)->find($id);
        self::assertInstanceOf(ExpenseCategory::class, $category);

        return $category->getName();
    }
}
