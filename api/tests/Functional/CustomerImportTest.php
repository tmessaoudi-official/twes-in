<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Audit\Domain\Model\AuditLog;
use App\CustomFields\Domain\Model\CustomFieldDefinition;
use App\CustomFields\Domain\ValueObject\CustomFieldEntity;
use App\CustomFields\Domain\ValueObject\CustomFieldType;
use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\ImportExport\Application\ImportSettings;
use App\ImportExport\Application\Undo\RestoreUndoneImport;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\Model\CustomerGroup;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\InvalidSettingValue;
use App\Settings\Application\PhoneSettings;
use App\Settings\Application\ResolveSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Application\Spreadsheet\SpreadsheetFormat;
use App\Shared\Domain\ValueObject\CheckMark;
use App\Shared\Infrastructure\Spreadsheet\OpenSpoutWriter;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\MarkingFiscalPresets;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/** Customers imported from a file (docs/SPEC.md § 7, 2026-09-17 and 2026-09-19). */
final class CustomerImportTest extends ApiTestCase
{
    private const string MATRICULE = '1234567A/B/M/000';
    private const string HEADER = 'number,name,kind,matricule_fiscal,customer_group,default_tax_codes,default_discount_rate,active,email,custom.employees';

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $now = self::heldNow();
        $this->em()->persist(CustomerGroup::create($this->company, 'Grossistes', null, $now));
        $this->em()->persist(CustomFieldDefinition::create($this->company, CustomFieldEntity::Customer, 'employees', 'Salariés', CustomFieldType::Number, false, [], 1, $now));
        $this->em()->flush();
    }

    public function testAPreviewSaysWhatWouldHappenAndStoresNothing(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import($this->twoCustomers(), dryRun: true);

        $this->assertImportStands();
        self::assertSame(['committed' => false, 'created' => [2, 3], 'updated' => [], 'unchanged' => [], 'rejected' => [], 'changes' => [], 'notes' => [], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        self::assertSame(0, $this->customers());
        self::assertSame(0, $this->numberOf("SELECT COUNT(*) FROM audit_log WHERE action = 'customer.created'"));
        $this->getJson($this->companyPath().'/customers');
        self::assertResponseIsSuccessful('the session outlives a preview');
    }

    public function testAnImportCreatesEveryRowUnderTheRulesOfTheCustomerForm(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import($this->twoCustomers());

        $this->assertImportStands();
        self::assertSame(['committed' => true, 'created' => [2, 3], 'updated' => [], 'unchanged' => [], 'rejected' => [], 'changes' => [], 'notes' => [], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        $business = $this->customer('CLI-0001');
        self::assertSame('Carthage Conseil', $business->getProfile()->name);
        self::assertSame(['matricule_fiscal' => self::MATRICULE], $business->getProfile()->identifiers);
        self::assertSame('Grossistes', $business->getGroup()?->getName());
        self::assertSame([$this->taxId('TVA19')], $business->getDefaultTaxComponentIds());
        self::assertSame('5.500', $business->getProfile()->defaultDiscountRate, 'a decimal comma is read as a point');
        self::assertFalse($business->isActive());
        self::assertSame(['employees' => 12], $business->getCustomFields(), 'a number field gets a number, not text');
        self::assertSame('TN', $business->getProfile()->billingAddress->countryCode, 'an address without a country is in the company’s');
        $person = $this->customer('CLI-0002');
        self::assertSame('individual', $person->getProfile()->kind->value);
        self::assertTrue($person->isActive());
        self::assertSame('standard', $person->getTaxRegime()->getCode());
        self::assertSame(2, $this->numberOf("SELECT COUNT(*) FROM audit_log WHERE action = 'customer.created'"));
    }

    /**
     * Every flush walks every entity the unit of work manages, so a file whose written rows stay managed costs the
     * square of its length: a thousand rows ran past PHP's thirty seconds (docs/SPEC.md § 7, 2026-09-19).
     */
    public function testWhatARowWroteIsNoLongerManagedOnceItIsWritten(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import($this->twoCustomers());

        $this->assertImportStands();
        $this->assertNothingImportedIsManaged();
    }

    public function testOneRejectedRowStoresNothingAndNamesItsLineAndColumn(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import(self::HEADER."\nCLI-0001,Carthage Conseil,company,".self::MATRICULE.",,,,,,\n\nCLI-0002,Sonia Ben Ali,individual,,Inconnus,,,,,\n");

        $this->assertImportStopped();
        $report = $this->json();
        self::assertFalse($report['committed']);
        self::assertSame([2], $report['created'], 'what the valid rows would have done');
        self::assertSame(
            [['line' => 4, 'column' => 'customer_group', 'code' => 'unknown_group', 'params' => ['name' => 'Inconnus'], 'message' => 'The company has no customer group named "Inconnus". Create it first.']],
            $report['rejected'],
            'the line the author sees, the empty one counted',
        );
        self::assertSame(0, $this->customers(), 'the valid row was not stored either');
    }

    /**
     * The law asks for the matricule fiscal on the invoice, not on the customer: a business customer a file brings
     * without it is created, and the preview says it is missing, so that a shop's three hundred trade customers are not
     * three hundred refusals (docs/SPEC.md § 7, 2026-10-09 10:40, question 3).
     */
    public function testABusinessCustomerWithoutItsIdentifierIsImportedWithAWarning(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import(self::HEADER."\nCLI-0001,Carthage Conseil,company,,,,,,,\n");

        $this->assertImportStands();
        self::assertSame([2], $this->json()['created'] ?? null);
        self::assertSame([], $this->json()['rejected'] ?? null);
        self::assertSame(
            [['line' => 2, 'column' => 'matricule_fiscal', 'code' => 'identifier_missing', 'params' => ['identifier' => 'matricule_fiscal']]],
            $this->json()['notes'] ?? null,
        );
        $business = $this->customer('CLI-0001');
        self::assertSame('company', $business->getProfile()->kind->value);
        self::assertSame([], $business->getProfile()->identifiers);
    }

    /** The kind in the words the screen shows, and a day as people here write it. */
    public function testAKindAndADayAreReadAsPeopleWriteThem(): void
    {
        $this->em()->persist(CustomFieldDefinition::create($this->company, CustomFieldEntity::Customer, 'since', 'Client depuis', CustomFieldType::Date, false, [], 2, self::heldNow()));
        $this->em()->flush();
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import("number,name,kind,matricule_fiscal,custom.since\nCLI-0001,Carthage Conseil,Société,".self::MATRICULE.",15/03/2026\nCLI-0002,Amel Ben Ali,Particulier,,\nCLI-0003,Sfax Outillage,entreprise,".self::MATRICULE.",\n");

        $this->assertImportStands();
        self::assertSame([2, 3, 4], $this->json()['created'] ?? null);
        self::assertSame(['company', 'individual', 'company'], [
            $this->customer('CLI-0001')->getProfile()->kind->value,
            $this->customer('CLI-0002')->getProfile()->kind->value,
            $this->customer('CLI-0003')->getProfile()->kind->value,
        ]);
        self::assertSame('2026-03-15', $this->customer('CLI-0001')->getCustomFields()['since'] ?? null);
    }

    /** A row that says nothing of its kind is a business when it carries an identifier, and a person otherwise. */
    public function testABlankKindIsABusinessOnlyWhenTheRowCarriesAnIdentifier(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import(self::HEADER."\nCLI-0001,Carthage Conseil,,".self::MATRICULE.",,,,,,\nCLI-0002,Amel Ben Ali,,,,,,,,\n");

        $this->assertImportStands();
        self::assertSame([2, 3], $this->json()['created'] ?? null);
        self::assertSame([], $this->json()['notes'] ?? null, 'a person is asked for no identifier');
        self::assertSame('company', $this->customer('CLI-0001')->getProfile()->kind->value);
        self::assertSame('individual', $this->customer('CLI-0002')->getProfile()->kind->value);
    }

    /** As a spreadsheet writes it: spaced out, in lower case. Kept as the preset writes it. */
    public function testAnIdentifierIsReadWithoutItsSpacesAndInCapitals(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import(self::HEADER."\nCLI-0001,Carthage Conseil,company,\"1234567 a / b / m / 000\",,,,,,\n");

        $this->assertImportStands();
        self::assertSame([2], $this->json()['created'] ?? null);
        self::assertSame(['matricule_fiscal' => self::MATRICULE], $this->customer('CLI-0001')->getProfile()->identifiers);
    }

    /**
     * A refusal reaches the person in their language through a stable code and its parameters, whichever rule made
     * it: the importer's own, the customer form's, a custom field's, or the file repeating a number (docs/SPEC.md
     * § 7, 2026-09-19).
     */
    public function testEveryRejectedRowCarriesACodeAndItsParameters(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import(
            "number,name,kind,tax_regime_code,default_tax_codes,default_discount_rate,active,custom.employees\n"
            .",Sans numéro,individual,,,,,\n"
            ."CLI-0003,Robot,robot,,,,,\n"
            ."CLI-0004,Régime,individual,exotique,,,,\n"
            ."CLI-0005,Taxe,individual,,XX,,,\n"
            ."CLI-0006,Remise,individual,,,150,,\n"
            ."CLI-0007,Actif,individual,,,,peut-être,\n"
            ."CLI-0008,Salariés,individual,,,,,beaucoup\n"
            ."CLI-0003,Double,individual,,,,,\n",
            dryRun: true,
        );

        $this->assertImportStands();
        $rejected = \array_map(
            static fn (mixed $row): array => \is_array($row) ? [$row['line'] ?? null, $row['column'] ?? null, $row['code'] ?? null, $row['params'] ?? null] : [],
            $this->arrayAt($this->json(), 'rejected'),
        );
        self::assertSame([
            [2, 'number', 'value_required', []],
            [3, 'kind', 'not_one_of', ['choices' => 'company, individual']],
            [4, 'tax_regime_code', 'unknown_tax_regime', ['code' => 'exotique']],
            [5, 'default_tax_codes', 'unknown_tax_code', ['code' => 'XX']],
            [6, 'default_discount_rate', 'invalid_rate', []],
            [7, 'active', 'not_yes_or_no', []],
            [8, 'custom.employees', 'not_a_number', []],
            [9, 'number', 'duplicate_in_file', ['line' => 3]],
        ], $rejected);
    }

    /**
     * A file is held to the customer form's own rules for what the domain does not check: an address, a telephone, a
     * website, a country and every length. A country the column cannot hold was a server error on the preview, with no
     * line named.
     */
    public function testAFileIsHeldToTheFormsRulesForContactDetailsAndAddresses(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import(
            "number,name,kind,email,phone,website,billing_country_code,billing_city,shipping_postal_code\n"
            ."CLI-0010,Courriel,individual,pas-un-courriel,,,,,\n"
            ."CLI-0011,Téléphone,individual,,appeler le standard,,,,\n"
            ."CLI-0012,Site,individual,,,pas un site,,,\n"
            ."CLI-0013,Pays,individual,,,,France,,\n"
            .'CLI-0014,Ville,individual,,,,TN,'.str_repeat('x', 121).",\n"
            ."CLI-0015,Livraison,individual,,,,,,123456789012345678901\n"
            ."CLI-0016,Minuscules,individual,compta@exemple.tn,+216 71 000 000,https://exemple.tn,tn,Tunis,\n",
            dryRun: true,
        );

        $this->assertImportStands();
        $rejected = \array_map(
            static fn (mixed $row): array => \is_array($row) ? [$row['line'] ?? null, $row['column'] ?? null, $row['code'] ?? null, $row['params'] ?? null] : [],
            $this->arrayAt($this->json(), 'rejected'),
        );
        self::assertSame([
            [4, 'website', 'invalid_website', []],
            [5, 'billing_country_code', 'invalid_country', []],
            [6, 'billing_city', 'invalid_text', ['max' => 120]],
            [7, 'shipping_postal_code', 'invalid_text', ['max' => 20]],
        ], $rejected);
        self::assertSame([2, 3, 8], $this->arrayAt($this->json(), 'created'), 'a country written in small letters is the same country');
        // A doubtful e-mail or phone is set aside rather than losing the customer (docs/SPEC.md § 7, 2026-10-22 18:09).
        self::assertSame([
            ['line' => 2, 'column' => 'email', 'code' => 'set_aside', 'params' => ['value' => 'pas-un-courriel', 'reason' => 'invalid_email']],
            ['line' => 3, 'column' => 'phone', 'code' => 'set_aside', 'params' => ['value' => 'appeler le standard', 'reason' => 'invalid_phone']],
        ], $this->json()['notes']);
    }

    /**
     * A business customer's misshapen registration number is set aside: the customer is written without it, still a
     * business since the row named one, marked « À vérifier » with what the file held, and said as missing besides.
     */
    public function testAMisshapenRegistrationNumberIsSetAsideAndTheCustomerMarked(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import("number,name,matricule_fiscal,phone\nCLI-0030,Quincaillerie du Port,pas-un-matricule,le standard\n");

        $this->assertImportStands();
        self::assertSame([2], $this->arrayAt($this->json(), 'created'));
        self::assertSame([
            ['line' => 2, 'column' => 'phone', 'code' => 'set_aside', 'params' => ['value' => 'le standard', 'reason' => 'invalid_phone']],
            ['line' => 2, 'column' => 'matricule_fiscal', 'code' => 'set_aside', 'params' => ['value' => 'pas-un-matricule', 'reason' => 'identifier_part', 'identifier' => 'matricule_fiscal', 'example' => '1234567A/B/M/000', 'part' => 'number']],
            ['line' => 2, 'column' => 'matricule_fiscal', 'code' => 'identifier_missing', 'params' => ['identifier' => 'matricule_fiscal']],
        ], $this->json()['notes'], 'what was set aside is said before what it leaves missing');
        $customer = $this->customer('CLI-0030');
        self::assertSame('company', $customer->getProfile()->kind->value, 'a row naming a registration number names a business');
        self::assertSame([], array_filter($customer->getProfile()->identifiers), 'nothing invalid is stored');
        self::assertNull($customer->getProfile()->phone);
        self::assertSame("Téléphone du fichier\u{a0}: «\u{a0}le standard\u{a0}», mis de côté\u{a0}: ce n’est pas un numéro de téléphone.\nMatricule fiscal du fichier\u{a0}: «\u{a0}pas-un-matricule\u{a0}», mis de côté\u{a0}: sa forme ne correspond pas (exemple\u{a0}: 1234567A/B/M/000).", $customer->getCheckMark()->note);
    }

    /**
     * A file's phones are read as the form reads them (row 207): by the customer's country, kept as E.164; one of the
     * wrong length is set aside with its country's example; one outside the numbers handed out marks the customer.
     */
    public function testAFilesPhonesAreReadByTheCustomersCountry(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import("number,name,phone,billing_country_code\nCLI-0040,Atelier Ben Ali,71 900 868,\nCLI-0041,Atelier Mercier,01 23 45 67 89,FR\nCLI-0042,Atelier Court,71 900,\nCLI-0043,Atelier Hors Plan,11 111 111,\n");

        $this->assertImportStands();
        self::assertSame([2, 3, 4, 5], $this->arrayAt($this->json(), 'created'));
        // Outside the numbers handed out, under the platform's « Refuser » (its default, ruled 2026-10-29): set aside.
        self::assertSame([
            ['line' => 4, 'column' => 'phone', 'code' => 'set_aside', 'params' => ['value' => '71 900', 'reason' => 'phone_length', 'example' => '+216 30 010 123', 'callingCode' => '+216']],
            ['line' => 5, 'column' => 'phone', 'code' => 'set_aside', 'params' => ['value' => '11 111 111', 'reason' => 'phone_outside_ranges', 'example' => '+216 30 010 123', 'callingCode' => '+216']],
        ], $this->json()['notes']);
        self::assertSame(['+21671900868', '+33123456789', null, null], \array_map(fn (string $number): ?string => $this->customer($number)->getProfile()->phone, ['CLI-0040', 'CLI-0041', 'CLI-0042', 'CLI-0043']));
        self::assertStringContainsString('(exemple', (string) $this->customer('CLI-0042')->getCheckMark()->note);
        self::assertTrue($this->customer('CLI-0043')->getCheckMark()->marked, 'a number set aside is « À vérifier »');

        // Under « Garder et marquer À vérifier », kept and the customer marked.
        $this->em()->persist(new Setting(SettingAddress::platform(), PhoneSettings::OUTSIDE_RANGES, PhoneSettings::KEEP, self::heldNow()));
        $this->em()->flush();
        $this->import("number,name,phone\nCLI-0044,Atelier Gardé,11 111 112\n");
        $this->assertImportStands();
        self::assertSame([
            ['line' => 2, 'column' => 'phone', 'code' => 'phone_kept_to_check', 'params' => ['value' => '11 111 112']],
        ], $this->json()['notes'], 'the report says the number was kept to be checked, on its cell');
        self::assertSame('+21611111112', $this->customer('CLI-0044')->getProfile()->phone);
        self::assertTrue($this->customer('CLI-0044')->getCheckMark()->marked, 'a number outside the plan is « À vérifier »');
        $this->import("number,name,phone\nCLI-0044,Atelier Gardé,+216 11 111 112\n", mode: 'upsert');
        $this->assertImportStands();
        self::assertSame([], $this->json()['notes'], 'the number the customer already holds is not said again');
    }

    /**
     * A file changing regimes moves many customers at once: the preview and the report say, on each row whose regime
     * changes, the drafts the new regime refuses a tax of or leaves bare, as the customer's screen asks before one. Nothing
     * is refused for it (the regime is the customer's, the drafts are corrected after), and a person who may not read the
     * invoices is told no count of them.
     */
    public function testAFileChangingRegimesSaysTheDraftsEachReaches(): void
    {
        $this->signedIn(['customer.read', 'customer.write', 'invoice.read', 'invoice.write']);
        $this->import("number,name,tax_regime_code\nCLI-0050,Atelier Taxé,standard\nCLI-0051,Atelier Exonéré,exempt\nCLI-0052,Atelier Sans Brouillon,standard\nCLI-0053,Atelier Tel Quel,standard\n");
        $this->assertImportStands();
        $this->draftInvoice('CLI-0050', ['TVA19']);
        $this->draftInvoice('CLI-0051', []);
        $this->draftInvoice('CLI-0053', ['TVA19']);
        $file = "number,name,tax_regime_code\nCLI-0050,Atelier Taxé,exempt\nCLI-0051,Atelier Exonéré,standard\nCLI-0052,Atelier Sans Brouillon,exempt\nCLI-0053,Atelier Tel Quel,standard\n";

        $this->createUser('clerk@twes.local', 'password-1234', $this->found(), ['customer.read', 'customer.write'], 'clerk');
        $this->login('clerk@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        $this->import($file, mode: 'upsert', dryRun: true);
        $this->assertImportStands();
        self::assertSame([], $this->json()['notes'], 'no count of invoices to a person who may not read them');

        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        $said = [
            ['line' => 2, 'column' => 'tax_regime_code', 'code' => 'regime_refuses_drafts', 'params' => ['regime' => 'exempt', 'count' => 1]],
            ['line' => 3, 'column' => 'tax_regime_code', 'code' => 'regime_leaves_drafts_bare', 'params' => ['regime' => 'standard', 'count' => 1]],
        ];
        $this->import($file, mode: 'upsert', dryRun: true);
        $this->assertImportStands();
        self::assertSame($said, $this->json()['notes'], 'the preview says the drafts each change reaches, and only those');
        $this->import($file, mode: 'upsert');
        $this->assertImportStands();
        self::assertSame([2, 3, 4], $this->arrayAt($this->json(), 'updated'), 'nothing is refused for the drafts it reaches');
        self::assertSame($said, $this->json()['notes'], 'the report says it again');
        self::assertSame(['exempt', 'standard'], [$this->customer('CLI-0050')->getTaxRegime()->getCode(), $this->customer('CLI-0051')->getTaxRegime()->getCode()]);
    }

    /** Taking that import back moves the regimes again: the drafts written since are reached as the file reached them. */
    public function testTakingBackAFileThatChangedRegimesSaysTheDraftsItReaches(): void
    {
        $this->signedIn(['company.read', 'customer.read', 'customer.write', 'invoice.read', 'invoice.write']);
        $this->stepUp('password-1234');
        $this->import("number,name,tax_regime_code\nCLI-0070,Atelier Exonéré,exempt\nCLI-0071,Atelier Sans Brouillon,exempt\n");
        $this->assertImportStands();
        $this->import("number,name,tax_regime_code\nCLI-0070,Atelier Exonéré,standard\nCLI-0071,Atelier Sans Brouillon,standard\nCLI-0072,Atelier Neuf,standard\n", mode: 'upsert');
        $this->assertImportStands();
        $run = $this->stringAt($this->json(), 'run');
        $this->draftInvoice('CLI-0070', ['TVA19']);

        $this->queueJob($this->companyPath().'/import-runs/'.$run.'/undo-job');

        $this->assertImportStands();
        self::assertSame(['CLI-0070 Atelier Exonéré', 'CLI-0071 Atelier Sans Brouillon'], $this->json()['changesPutBack']);
        self::assertSame(
            [['label' => 'CLI-0070 Atelier Exonéré', 'column' => 'tax_regime_code', 'code' => 'regime_refuses_drafts', 'params' => ['regime' => 'exempt', 'count' => 1]]],
            $this->json()['changesNoted'],
            'the draft its regime put back refuses is said, and a customer with none is not',
        );

        // The bin's restore writes the file's regimes again, over the drafts written meanwhile.
        $removal = $this->stringAt($this->json(), 'removal');
        $this->draftInvoice('CLI-0071', []);
        $this->queueJob($this->companyPath().'/record-removals/'.$removal.'/restore-job');
        $this->assertImportStands();
        self::assertSame(
            [['kind' => RestoreUndoneImport::CHANGES_NOTED, 'id' => $run, 'params' => ['count' => 1, 'names' => 'CLI-0071 Atelier Sans Brouillon']]],
            $this->effects(RestoreUndoneImport::CHANGES_NOTED),
        );
    }

    /**
     * A customer whose invoice is copied on a schedule changes regime in a file like any other: counting the copies its
     * change reaches must leave nothing behind for the rows after it, which are written and let go one by one.
     */
    public function testAFileChangingTheRegimeOfACustomerInvoicedOnAScheduleStands(): void
    {
        $this->signedIn(['customer.read', 'customer.write', 'invoice.read', 'invoice.write']);
        $this->import("number,name,tax_regime_code\nCLI-0060,Atelier Abonné,standard\nCLI-0061,Atelier Voisin,standard\n");
        $this->assertImportStands();
        $model = $this->draftInvoice('CLI-0060', ['TVA19']);
        $this->postJson($this->companyPath().'/recurring-invoices', ['modelInvoiceId' => $model, 'unit' => 'week', 'every' => 1, 'startsOn' => self::dayOf($this->company), 'endsOn' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->import("number,name,tax_regime_code\nCLI-0060,Atelier Abonné,exempt\nCLI-0061,Atelier Voisin,exempt\n", mode: 'upsert');
        $this->assertImportStands();

        self::assertSame([2, 3], $this->arrayAt($this->json(), 'updated'));
        self::assertSame(
            [
                ['line' => 2, 'column' => 'tax_regime_code', 'code' => 'regime_refuses_drafts', 'params' => ['regime' => 'exempt', 'count' => 1]],
                ['line' => 2, 'column' => 'tax_regime_code', 'code' => 'regime_refuses_models', 'params' => ['regime' => 'exempt', 'count' => 1]],
            ],
            $this->json()['notes'],
            'the draft, and apart from it the copies to come',
        );
        self::assertSame(['exempt', 'exempt'], [$this->customer('CLI-0060')->getTaxRegime()->getCode(), $this->customer('CLI-0061')->getTaxRegime()->getCode()]);
    }

    /**
     * Where the preset answers « mark » for a matricule's letter part (docs/SPEC.md § 7, 2026-11-18 11:25, B75), a file's
     * number with a letter outside the part's set is kept as the form keeps it, the customer marked « À vérifier » with
     * the part named, and the report says so on its cell; the same number sent again is not said again. Under the shipped
     * preset, which refuses it, the cell is set aside as before.
     */
    public function testAMatriculeKeptWithALetterThePresetOnlyMarksIsSaidOnItsCell(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $this->import("number,name,kind,matricule_fiscal\nCLI-0050,Atelier Refusé,company,1234567A/F/M/000\n");
        $this->assertImportStands();
        self::assertSame([
            ['line' => 2, 'column' => 'matricule_fiscal', 'code' => 'set_aside', 'params' => ['value' => '1234567A/F/M/000', 'reason' => 'identifier_part', 'identifier' => 'matricule_fiscal', 'example' => '1234567A/B/M/000', 'part' => 'vat_code']],
            ['line' => 2, 'column' => 'matricule_fiscal', 'code' => 'identifier_missing', 'params' => ['identifier' => 'matricule_fiscal']],
        ], $this->json()['notes'], 'the shipped preset refuses the letter, on its cell, and the company is left without its number');

        // A fresh kernel, kept across the requests, whose presets mark the VAT code's letter.
        $this->client->getKernel()->shutdown();
        $this->client->getKernel()->boot();
        $this->client->disableReboot();
        static::getContainer()->set(FiscalPresets::class, MarkingFiscalPresets::of(['vat_code']));

        $this->import("number,name,kind,matricule_fiscal\nCLI-0051,Atelier Marqué,company,1234567 a f m 000\n");
        $this->assertImportStands();
        self::assertSame([
            ['line' => 2, 'column' => 'matricule_fiscal', 'code' => 'identifier_kept_to_check', 'params' => ['value' => '1234567 a f m 000']],
        ], $this->json()['notes']);
        $kept = $this->customer('CLI-0051');
        self::assertSame(['matricule_fiscal' => '1234567A/F/M/000'], $kept->getProfile()->identifiers);
        self::assertTrue($kept->getCheckMark()->marked);
        self::assertStringContainsString('1234567A/F/M/000', (string) $kept->getCheckMark()->note, 'the note names the number as stored');
        self::assertStringNotContainsString('doubt.', (string) $kept->getCheckMark()->note, 'in words, never a key');

        $this->import("number,name,kind,matricule_fiscal\nCLI-0051,Atelier Marqué,company,1234567A/F/M/000\n", mode: 'upsert');
        $this->assertImportStands();
        self::assertSame([], $this->json()['notes'], 'the number the customer already holds is not said again');
    }

    /**
     * A customer stored before a rule keeps what a file leaves alone: a stored value today's rule refuses is refused
     * only once it changes (row 208, 2026-10-27 17:51, which replaces holding the whole record to the rule).
     */
    public function testAFileUpdatingACustomerStoredBeforeARuleLeavesWhatItDoesNotWrite(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $this->import("number,name,kind,email\nCLI-0001,Carthage Conseil,individual,compta@carthage.tn\n");
        $this->assertImportStands();
        $this->em()->getConnection()->executeStatement("UPDATE customer SET email = 'compta@' WHERE number = 'CLI-0001'");

        $this->import("number,name\nCLI-0001,Carthage Conseil Group\n", mode: 'upsert', dryRun: true);

        $this->assertImportStands();
        self::assertSame([[], [2]], [$this->arrayAt($this->json(), 'rejected'), $this->arrayAt($this->json(), 'updated')]);
    }

    /** A tax switched off since stays with the customer a file updates without naming its taxes. */
    public function testAFileUpdatingACustomerKeepsATaxSwitchedOffSince(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $this->import("number,name,kind,default_tax_codes\nCLI-0001,Carthage Conseil,individual,TVA19\n");
        $this->assertImportStands();
        $this->em()->clear();
        $held = $this->customer('CLI-0001')->getDefaultTaxComponentIds();
        self::assertCount(1, $held);
        $this->em()->getConnection()->executeStatement("UPDATE tax_component SET is_active = false WHERE code = 'TVA19'");

        $this->import("number,name\nCLI-0001,Carthage Conseil Group\n", mode: 'upsert');

        $this->assertImportStands();
        self::assertSame([[], [2]], [$this->arrayAt($this->json(), 'rejected'), $this->arrayAt($this->json(), 'updated')]);
        $this->em()->clear();
        self::assertSame($held, $this->customer('CLI-0001')->getDefaultTaxComponentIds());
    }

    public function testCreateModeRefusesAKnownNumberAndUpsertFillsInOnlyTheCellsTheRowHas(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $this->import(self::HEADER."\nCLI-0001,Carthage Conseil,company,".self::MATRICULE.",Grossistes,,,,compta@carthage.tn,12\n");
        $this->assertImportStands();
        $second = "number,name,email,custom.employees\nCLI-0001,Carthage Conseil Group,,\n";

        $this->import($second, dryRun: true);
        self::assertSame([['line' => 2, 'column' => 'number', 'code' => 'already_exists', 'params' => [], 'message' => 'A customer already has this number. Import in "create and update" mode to update it.']], $this->json()['rejected']);

        $this->import($second, mode: 'upsert');

        $this->assertImportStands();
        self::assertSame(['committed' => true, 'created' => [], 'updated' => [2], 'unchanged' => [], 'rejected' => [], 'changes' => [['line' => 2, 'column' => 'name', 'before' => 'Carthage Conseil', 'after' => 'Carthage Conseil Group']], 'notes' => [], 'alreadyImportedAt' => null, 'encoding' => 'utf-8'], $this->importReport());
        $this->assertNothingImportedIsManaged();
        $this->em()->clear();
        $updated = $this->customer('CLI-0001');
        self::assertSame('Carthage Conseil Group', $updated->getProfile()->name);
        self::assertSame('compta@carthage.tn', $updated->getProfile()->email, 'a blank cell keeps what is there');
        self::assertSame('Grossistes', $updated->getGroup()?->getName(), 'a column the file lacks keeps what is there');
        self::assertSame(['employees' => 12], $updated->getCustomFields());
        self::assertSame(['matricule_fiscal' => self::MATRICULE], $updated->getProfile()->identifiers);
    }

    public function testAFileWithAColumnNobodyDeclaresIsRefusedWhole(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import("number,name,colour\nCLI-0001,Carthage Conseil,red\n");

        $this->assertImportStopped();
        self::assertSame(['error' => 'unknown_columns', 'columns' => ['colour'], 'limit' => null, 'encoding' => 'utf-8'], $this->json());
    }

    /** A file in the shop's own words is read through the pairing a person made, which the next file is offered. */
    public function testAFileInItsOwnWordsIsReadThroughAPairingThatIsOfferedAgain(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $pairing = ['Réf. client' => 'number', 'Raison sociale [FR]' => 'name', 'Remarque' => ''];

        $this->import("Réf. client,Raison sociale [FR],Remarque\nCLI-0001,Carthage Conseil,à rappeler\n", pairing: $pairing);

        $this->assertImportStands();
        self::assertSame([2], $this->json()['created'] ?? null);
        self::assertSame(1, $this->customers());
        $this->getJson($this->companyPath().'/imports/customers');
        self::assertSame(
            [['heading' => 'Réf. client', 'column' => 'number'], ['heading' => 'Raison sociale [FR]', 'column' => 'name'], ['heading' => 'Remarque', 'column' => '']],
            $this->json()['lastPairing'] ?? null,
            'as the file wrote its headings, the one set aside included',
        );

        // A file in the subject's own words pairs nothing, and the shop's own way of writing is still the one offered.
        $this->import("number,name\nCLI-0002,Sousse Bois\n");
        $this->assertImportStands();
        $this->getJson($this->companyPath().'/imports/customers');
        self::assertSame(
            [['heading' => 'Réf. client', 'column' => 'number'], ['heading' => 'Raison sociale [FR]', 'column' => 'name'], ['heading' => 'Remarque', 'column' => '']],
            $this->json()['lastPairing'] ?? null,
            'a file needing no pairing leaves the last one offered',
        );
    }

    /**
     * The same file again is told it was imported, then kept as asked (the default); a company may have it refused
     * (« Paramètres », import.repeat_file), before it is confirmed as when it is, which leaves what the first one made.
     */
    public function testACompanyMayRefuseTheSameFileTwice(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $this->import($this->twoCustomers());
        $this->assertImportStands();

        $this->import($this->twoCustomers(), mode: 'upsert', dryRun: true);
        $this->assertImportStands('told, and kept as asked by default');
        self::assertNotNull($this->json()['alreadyImportedAt'] ?? null);

        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($this->found()), ImportSettings::REPEAT_FILE, SettingLevel::Company, 'refuse', null);
        foreach ([true, false] as $dryRun) {
            $this->import($this->twoCustomers(), mode: 'upsert', dryRun: $dryRun);
            $this->assertImportStopped();
            self::assertSame(['error' => 'already_imported', 'columns' => [], 'limit' => null, 'encoding' => 'utf-8'], $this->json());
        }
        self::assertSame(2, $this->customers());
        self::assertSame(1, $this->numberOf('SELECT COUNT(*) FROM import_run'));
    }

    /** A shop receiving files from several sources is offered no pairing when its owner says so; the last one stays kept. */
    public function testACompanyThatReusesNoPairingIsOfferedNoneAndGetsItBackWhenItDoes(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $this->import("Réf. client,Raison sociale [FR]\nCLI-0001,Carthage Conseil\n", pairing: ['Réf. client' => 'number', 'Raison sociale [FR]' => 'name']);
        $this->assertImportStands();
        $changes = static::getContainer()->get(ChangeSettings::class);

        $changes->change(new SettingContext($this->found()), ImportSettings::REUSE_LAST_PAIRING, SettingLevel::Company, false, null);
        $this->getJson($this->companyPath().'/imports/customers');
        self::assertSame([], $this->json()['lastPairing'] ?? null);
        // The screen says why none is offered: the company's setting, not a first import.
        self::assertFalse($this->json()['reusesLastPairing'] ?? null);

        $changes->change(new SettingContext($this->found()), ImportSettings::REUSE_LAST_PAIRING, SettingLevel::Company, true, null);
        $this->getJson($this->companyPath().'/imports/customers');
        self::assertSame([['heading' => 'Réf. client', 'column' => 'number'], ['heading' => 'Raison sociale [FR]', 'column' => 'name']], $this->json()['lastPairing'] ?? null);
        self::assertTrue($this->json()['reusesLastPairing'] ?? null);
    }

    /** The screen starts a CSV's encoding at the company's own: automatic (none) until its owner names one. */
    public function testTheGuideSaysTheEncodingTheCompanyReadsItsFilesIn(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->getJson($this->companyPath().'/imports/customers');
        self::assertArrayHasKey('csvEncoding', $this->json());
        self::assertNull($this->json()['csvEncoding']);

        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($this->found()), ImportSettings::CSV_ENCODING, SettingLevel::Company, 'windows-1256', null);
        $this->getJson($this->companyPath().'/imports/customers');
        self::assertSame('windows-1256', $this->json()['csvEncoding'] ?? null);
    }

    /** The screen starts a CSV's notation at the company's own: automatic decimals and the day first until its owner names others. */
    public function testTheGuideSaysTheNotationTheCompanyWritesItsFilesIn(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->getJson($this->companyPath().'/imports/customers');
        self::assertSame(['auto', 'day_first'], [$this->json()['decimalMark'] ?? null, $this->json()['dayOrder'] ?? null]);

        $settings = static::getContainer()->get(ChangeSettings::class);
        $settings->change(new SettingContext($this->found()), ImportSettings::DECIMAL_MARK, SettingLevel::Company, 'comma', null);
        $settings->change(new SettingContext($this->found()), ImportSettings::DAY_ORDER, SettingLevel::Company, 'year_first', null);
        $this->getJson($this->companyPath().'/imports/customers');
        self::assertSame(['comma', 'year_first'], [$this->json()['decimalMark'] ?? null, $this->json()['dayOrder'] ?? null]);
    }

    /**
     * One CSV may be written otherwise than the company's files: the notation chosen for it on the screen reads it, and
     * the company's stays for the next. A workbook's cells keep their own whatever is chosen.
     */
    public function testACsvIsReadInTheNotationChosenForIt(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($this->found()), ImportSettings::DECIMAL_MARK, SettingLevel::Company, 'comma', null);

        $this->import("number,name,kind,default_discount_rate\nCLI-0001,Carthage Conseil,company,2.5\n", notation: ['decimalMark' => 'point', 'dayOrder' => 'day_first']);
        $this->assertImportStands();

        $this->import("number,name,kind,default_discount_rate\nCLI-0003,Atlas Négoce,company,2.5\n");
        $this->assertImportStopped();
        self::assertSame(['decimal_mark'], \array_map(static fn (mixed $rejection): mixed => \is_array($rejection) ? $rejection['code'] : null, $this->arrayAt($this->json(), 'rejected')), 'the company\'s notation reads the next file');

        $path = (string) tempnam(sys_get_temp_dir(), 'import-test-');
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Xlsx, [['number', 'name', 'kind', 'default_discount_rate'], ['CLI-0002', 'Sonia Ben Ali', 'individual', '2.5']]);
        $contents = (string) file_get_contents($path);
        unlink($path);
        $this->import($contents, name: 'customers.xlsx', notation: ['decimalMark' => 'comma']);
        $this->assertImportStands();

        $this->em()->clear();
        self::assertSame(['2.500', '2.500'], [
            $this->customer('CLI-0001')->getProfile()->defaultDiscountRate,
            $this->customer('CLI-0002')->getProfile()->defaultDiscountRate,
        ]);
    }

    /** What a company may choose is what a file may be read in, and automatic: nothing else is stored. */
    public function testTheCompanysEncodingIsOneAFileMayBeReadIn(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->expectException(InvalidSettingValue::class);
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($this->found()), ImportSettings::CSV_ENCODING, SettingLevel::Company, 'latin-9', null);
    }

    /** The company as this kernel's entity manager holds it: a request reboots the kernel, which forgets the one set up. */
    private function found(): Company
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        self::assertInstanceOf(Company::class, $company);

        return $company;
    }

    public function testAPairingNamingNoColumnIsRefusedSayingWhich(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import("Réf. client,name\nCLI-0001,Carthage Conseil\n", pairing: ['Réf. client' => 'reference']);

        $this->assertImportStopped();
        self::assertSame(['error' => 'invalid_pairing', 'columns' => ['Réf. client'], 'limit' => null, 'encoding' => 'utf-8'], $this->json());
    }

    public function testAPairingThatIsNotHeadingsToColumnsIsRefused(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        foreach (['not json', '["number"]', '{"Réf": 1}', '"number"'] as $pairing) {
            $this->importFile($this->companyPath().'/import-jobs/customers', 'customers.csv', "number,name\nCLI-0001,Carthage Conseil\n", ['mode' => 'create', 'dryRun' => '1', 'pairing' => $pairing]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $pairing);
            self::assertSame(['unknown_choice', []], $this->refusalOf('pairing'), $pairing);
        }
    }

    /**
     * What the screen sends beside the file is refused on the value it sent, as a violation the screen reads, and a file
     * that never arrived on the file: the request is never answered as a whole not understood.
     */
    public function testWhatTheScreenSendsIsRefusedOnItsOwnValue(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $csv = "number,name\nCLI-0001,Carthage Conseil\n";
        $sent = [
            'no file' => ['upload', ['mode' => 'create'], 'file', 'value_required'],
            'a mode no import has' => ['file', ['mode' => 'merge'], 'mode', 'unknown_choice'],
            'a switch that is not a name' => ['file', ['mode' => 'create', 'switches' => [['recount']]], 'switches', 'unknown_choice'],
            'a choice that is not an answer' => ['file', ['mode' => 'create', 'choices' => ['vat' => ['standard']]], 'choices', 'unknown_choice'],
            'a decimal mark no file writes' => ['file', ['mode' => 'create', 'decimalMark' => 'apostrophe'], 'decimalMark', 'unknown_choice'],
            'a day order no file writes' => ['file', ['mode' => 'create', 'dayOrder' => 'week_first'], 'dayOrder', 'unknown_choice'],
        ];
        foreach ($sent as $what => [$part, $parameters, $field, $reason]) {
            $this->importFile($this->companyPath().'/import-jobs/customers', 'customers.csv', $csv, $parameters, field: $part);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $what);
            self::assertSame([$reason, []], $this->refusalOf($field), $what);
            self::assertCount(1, $this->refusals(), $what);
        }
        self::assertSame(0, $this->customers());
    }

    public function testNoImportYetOffersNoPairing(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->getJson($this->companyPath().'/imports/customers');

        self::assertSame([], $this->json()['lastPairing'] ?? null);
    }

    public function testAnXlsxFileIsReadTheSameWay(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $path = (string) tempnam(sys_get_temp_dir(), 'import-test-');
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Xlsx, [['number', 'name', 'kind'], ['CLI-0009', 'Sonia Ben Ali', 'individual']]);
        $contents = (string) file_get_contents($path);
        unlink($path);

        $this->import($contents, name: 'customers.xlsx');

        $this->assertImportStands();
        self::assertSame([2], $this->json()['created']);
        self::assertSame('Sonia Ben Ali', $this->customer('CLI-0009')->getProfile()->name);
    }

    /**
     * A company whose CSV files write decimals with a comma says so (import.decimal_mark): a point there is refused rather
     * than guessed at; a workbook's numbers are read as the reader writes them, with a point, whatever its CSV files do.
     */
    public function testACsvIsReadInTheCompanysNotationAndAWorkbookInItsOwn(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($this->found()), ImportSettings::DECIMAL_MARK, SettingLevel::Company, 'comma', null);

        // A point in a comma file is refused, never read as thousands set apart: the second row's e-mail is set aside,
        // and the row read without it keeps the file's notation.
        $this->import("number,name,kind,default_discount_rate,email\nCLI-0001,Carthage Conseil,company,\"12,5\",\nCLI-0003,Atlas Négoce,company,2.5,atlas@\n");
        $this->assertImportStopped();
        self::assertSame([[3, 'email', 'invalid_email', []], [3, 'default_discount_rate', 'decimal_mark', ['mark' => ',']]], \array_map(
            static fn (mixed $rejection): array => !\is_array($rejection) ? [] : [$rejection['line'], $rejection['column'], $rejection['code'], $rejection['params']],
            $this->arrayAt($this->json(), 'rejected'),
        ));

        $this->import("number,name,kind,default_discount_rate\nCLI-0001,Carthage Conseil,company,\"12,5\"\n");
        $this->assertImportStands();
        $path = (string) tempnam(sys_get_temp_dir(), 'import-test-');
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Xlsx, [['number', 'name', 'kind', 'default_discount_rate'], ['CLI-0002', 'Sonia Ben Ali', 'individual', '2.5']]);
        $contents = (string) file_get_contents($path);
        unlink($path);
        $this->import($contents, name: 'customers.xlsx');
        $this->assertImportStands();

        $this->em()->clear();
        self::assertSame(['12.500', '2.500'], [
            $this->customer('CLI-0001')->getProfile()->defaultDiscountRate,
            $this->customer('CLI-0002')->getProfile()->defaultDiscountRate,
        ]);
    }

    /** A workbook declaring a document type is refused whole, with a reason of its own the screen words, and nothing is read. */
    public function testAnXlsxDeclaringADocumentTypeIsRefusedWithItsOwnReason(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $path = (string) tempnam(sys_get_temp_dir(), 'import-test-');
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Xlsx, [['number', 'name', 'kind'], ['CLI-0009', 'Sonia Ben Ali', 'individual']]);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><!DOCTYPE sst [<!ENTITY e "x">]><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>&e;</t></si></sst>');
        $zip->close();
        $contents = (string) file_get_contents($path);
        unlink($path);

        $this->import($contents, name: 'customers.xlsx');

        $this->assertImportStopped();
        self::assertSame('xml_doctype', $this->json()['error']);
        self::assertSame(0, $this->customers());
    }

    /**
     * A discount Excel shows as « 5 % » holds 0.05: read as written, the customer would get a twentieth of one percent.
     * The row is refused, saying how to write it (docs/SPEC.md § 7, 2026-10-09 10:40, ruling 7).
     */
    public function testAnXlsxDiscountShownAsAPercentageIsRefusedSayingHowToWriteIt(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $path = (string) tempnam(sys_get_temp_dir(), 'import-test-');
        $writer = new XlsxWriter();
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['number', 'name', 'kind', 'default_discount_rate']));
        $writer->addRow(new Row([Cell::fromValue('CLI-0009'), Cell::fromValue('Sonia Ben Ali'), Cell::fromValue('individual'), Cell::fromValue(0.05, (new Style())->withFormat('0%'))]));
        $writer->close();
        $contents = (string) file_get_contents($path);
        unlink($path);

        $this->import($contents, dryRun: true, name: 'customers.xlsx');

        $this->assertImportStands();
        self::assertSame([['line' => 2, 'column' => 'default_discount_rate', 'code' => 'percent_sign', 'params' => [], 'message' => 'Write 5 for 5 %.']], $this->json()['rejected']);
    }

    /**
     * A file fills in a customer's own terms, credit limit, document language and exemption provision, stored where the
     * customer's settings tab stores them (docs/SPEC.md § 7, 2026-10-09 10:40, ruling 11); a blank cell keeps what is set.
     */
    public function testACustomersOwnSettingsAreFilledInFromTheFile(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import("number,name,kind,payment_terms_days,credit_limit,document_language,exemption_reference\nCLI-0001,Carthage Conseil,individual,45,\"12 500,500\",Anglais,Article 13 du Code de la TVA\n");

        $this->assertImportStands();
        self::assertSame([2], $this->json()['created']);
        self::assertSame(
            ['document.payment_terms_days' => 45, 'credit.limit' => '12500.500', 'document.language' => 'en', 'document.exemption_reference' => 'Article 13 du Code de la TVA'],
            $this->customerSettings('CLI-0001'),
        );

        $this->import("number,name,payment_terms_days,credit_limit,document_language,exemption_reference\nCLI-0001,Carthage Conseil,60,,,\n", 'upsert');

        $this->assertImportStands();
        self::assertSame([2], $this->json()['updated']);
        self::assertSame(
            ['document.payment_terms_days' => 60, 'credit.limit' => '12500.500', 'document.language' => 'en', 'document.exemption_reference' => 'Article 13 du Code de la TVA'],
            $this->customerSettings('CLI-0001'),
            'a blank cell keeps what the customer has',
        );
    }

    /**
     * An upsert says per customer what changes, old to new, as the file writes it, settings included; a row that
     * changes nothing is counted apart and writes nothing, not even to the journal (docs/SPEC.md § 7, 2026-10-09
     * 10:40, ruling 5).
     */
    public function testAnUpsertSaysWhatChangesAndWhatDoesNot(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);
        $this->import($this->twoCustomers());
        $this->assertImportStands();

        $this->import("number,name,default_discount_rate,payment_terms_days\nCLI-0001,Carthage Conseil SA,7,45\nCLI-0002,Sonia Ben Ali,,\n", 'upsert', dryRun: true);

        $this->assertImportStands();
        self::assertSame([2], $this->json()['updated']);
        self::assertSame([3], $this->json()['unchanged']);
        self::assertSame([
            ['line' => 2, 'column' => 'name', 'before' => 'Carthage Conseil', 'after' => 'Carthage Conseil SA'],
            ['line' => 2, 'column' => 'default_discount_rate', 'before' => '5.500', 'after' => '7.000'],
            ['line' => 2, 'column' => 'payment_terms_days', 'before' => '', 'after' => '45'],
        ], $this->json()['changes']);

        $journal = $this->numberOf("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'customer.%'");
        $this->import("number,name\nCLI-0002,Sonia Ben Ali\n", 'upsert');
        $this->assertImportStands();
        self::assertSame([2], $this->json()['unchanged']);
        self::assertSame($journal, $this->numberOf("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'customer.%'"), 'a row that changes nothing records nothing');
    }

    /** @return iterable<string, array{string, string, string, array<string, int|string>}> */
    public static function refusedSettings(): iterable
    {
        yield 'terms past the declared maximum' => ['payment_terms_days', '366', 'invalid_payment_terms', ['max' => 365]];
        yield 'terms that are no whole number' => ['payment_terms_days', '30 jours', 'invalid_payment_terms', ['max' => 365]];
        yield 'a credit limit below zero' => ['credit_limit', '-100', 'invalid_credit_limit', ['min' => '0']];
        yield 'a credit limit that is no amount' => ['credit_limit', 'beaucoup', 'invalid_credit_limit', ['min' => '0']];
        yield 'a language documents are not printed in' => ['document_language', 'allemand', 'not_one_of', ['choices' => 'fr, en, ar']];
        yield 'an exemption provision past its length' => ['exemption_reference', str_repeat('a', 201), 'invalid_text', ['max' => 200]];
    }

    /**
     * Each cell is held to its setting's own declaration, so a file allows what the settings tab allows; the row is
     * refused, naming the column and the bound, before the customer is written.
     *
     * @param array<string, int|string> $params
     */
    #[DataProvider('refusedSettings')]
    public function testASettingTheTabWouldRefuseIsRefusedOnItsColumn(string $column, string $cell, string $code, array $params): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import("number,name,kind,$column\nCLI-0001,Carthage Conseil,individual,\"$cell\"\n", dryRun: true);

        $this->assertImportStands();
        $rejected = $this->json()['rejected'];
        self::assertIsArray($rejected);
        self::assertSame([[2, $column, $code, $params]], \array_map(static fn (mixed $row): array => \is_array($row) ? [$row['line'] ?? null, $row['column'] ?? null, $row['code'] ?? null, $row['params'] ?? null] : [], $rejected));
    }

    /**
     * A refused row says every fault it holds at once, the form's rules and the cells read alike, in the order of its
     * columns, so a person fixes a file in one pass rather than one fault per try (docs/SPEC.md § 7, 2026-10-09 10:40, ruling 9).
     */
    public function testARefusedRowListsEveryFaultAtOnce(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import("number,name,kind,email,website,customer_group,default_discount_rate,payment_terms_days,active\nCLI-0001,Carthage Conseil,cooperative,not-an-email,not a website,Nowhere,5%,366,peut-être\n", dryRun: true);

        $this->assertImportStands();
        self::assertSame(
            [[2, 'kind', 'not_one_of'], [2, 'email', 'invalid_email'], [2, 'website', 'invalid_website'], [2, 'customer_group', 'unknown_group'], [2, 'default_discount_rate', 'percent_sign'], [2, 'payment_terms_days', 'invalid_payment_terms'], [2, 'active', 'not_yes_or_no']],
            $this->rejectedCells(),
            'in the order of the template’s columns',
        );
        self::assertSame(0, $this->customers());
    }

    public function testWhatIsNotASpreadsheetIsRefused(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import('%PDF-1.7', name: 'customers.pdf');
        $this->assertImportStopped();
        self::assertSame(['file_format', []], $this->refusalOf('file'));

        $this->import('not a zip archive', name: 'customers.xlsx');
        $this->assertImportStopped();
        self::assertSame('unreadable', $this->json()['error']);
    }

    public function testSomebodyWhoCannotWriteCustomersIsAnsweredAsAStranger(): void
    {
        $this->signedIn(['customer.read']);

        $this->import($this->twoCustomers(), dryRun: true);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /** @return list<array{mixed, mixed, mixed}> each rejection's line, column and code, in the report's order */
    private function rejectedCells(): array
    {
        $rejected = $this->json()['rejected'];
        self::assertIsArray($rejected);

        return array_values(\array_map(static fn (mixed $row): array => \is_array($row) ? [$row['line'] ?? null, $row['column'] ?? null, $row['code'] ?? null] : [null, null, null], $rejected));
    }

    /**
     * The settings stored on the customer itself, by key: what its settings tab shows as the customer's own.
     *
     * @return array<string, mixed>
     */
    private function customerSettings(string $number): array
    {
        $context = new SettingContext(company: $this->company, customerId: $this->customer($number)->getId());
        $own = [];
        foreach (['document.payment_terms_days', 'credit.limit', 'document.language', 'document.exemption_reference'] as $key) {
            $resolved = static::getContainer()->get(ResolveSettings::class)->one($context, $key);
            if (SettingLevel::Customer === $resolved->source) {
                $own[$key] = $resolved->value;
            }
        }

        return $own;
    }

    private function twoCustomers(): string
    {
        return self::HEADER
            ."\nCLI-0001,Carthage Conseil,company,".self::MATRICULE.',Grossistes,TVA19,"5,5",non,compta@carthage.tn,12'
            ."\nCLI-0002,Sonia Ben Ali,individual,,,,,,,\n";
    }

    /** A note in « to_check » marks the customer with it, and a blank cell keeps the mark. */
    public function testTheToCheckColumnMarksACustomerWithItsNoteAndABlankCellKeepsIt(): void
    {
        $this->signedIn(['customer.read', 'customer.write']);

        $this->import("number,name,kind,to_check\nCLI-0009,Sonia Ben Ali,individual,adresse à confirmer\n");
        $this->assertImportStands();
        self::assertEquals(new CheckMark(true, 'adresse à confirmer'), $this->customer('CLI-0009')->getCheckMark());

        $this->import("number,name,to_check\nCLI-0009,Sonia Ben Ali,\n", mode: 'upsert');
        self::assertSame([[], [2]], [$this->json()['updated'] ?? null, $this->json()['unchanged'] ?? null], 'a blank cell keeps the mark');
    }

    /**
     * @param array<string, string>|null $pairing
     * @param array<string, string>      $notation
     */
    private function import(string $contents, string $mode = 'create', bool $dryRun = false, string $name = 'customers.csv', ?array $pairing = null, array $notation = []): void
    {
        $parameters = ['mode' => $mode, 'dryRun' => $dryRun ? '1' : '0', ...$notation];
        if (null !== $pairing) {
            $parameters['pairing'] = json_encode($pairing, \JSON_THROW_ON_ERROR);
        }
        $this->importFile($this->companyPath().'/import-jobs/customers', $name, $contents, $parameters);
    }

    /** @param list<string> $permissions */
    private function signedIn(array $permissions): void
    {
        $this->createUser('sales@twes.local', 'password-1234', $this->company, $permissions, 'member');
        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }

    /** Read straight after the request, on the entity manager that served it: the next request reboots the kernel. */
    private function assertNothingImportedIsManaged(): void
    {
        $managed = $this->em()->getUnitOfWork()->getIdentityMap();
        self::assertSame([], $managed[Customer::class] ?? [], 'no customer a row wrote is still managed');
        self::assertSame([], $managed[AuditLog::class] ?? [], 'no audit row is still managed');
    }

    private function customers(): int
    {
        return $this->numberOf('SELECT COUNT(*) FROM customer WHERE company_id = ?', [$this->company->getId()->toRfc4122()]);
    }

    /** @param list<string> $parameters */
    private function numberOf(string $sql, array $parameters = []): int
    {
        $count = $this->em()->getConnection()->fetchOne($sql, $parameters);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function customer(string $number): Customer
    {
        $customer = $this->em()->getRepository(Customer::class)->findOneBy(['number' => $number]);
        self::assertInstanceOf(Customer::class, $customer);

        return $customer;
    }

    /** @param list<string> $taxCodes the one line's taxes */
    private function draftInvoice(string $customerNumber, array $taxCodes): string
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);
        $this->postJson($this->companyPath().'/invoices', [
            'customerId' => $this->customer($customerNumber)->getId()->toRfc4122(),
            'establishmentId' => null,
            'customerReference' => null,
            'notesPrinted' => null,
            'notesInternal' => null,
            'discountAmount' => null,
            'supplyDate' => null,
            'paymentTermsDays' => null,
            'documentTaxComponentIds' => [],
            'lines' => [['description' => 'Pose', 'quantity' => '1', 'unitId' => $unit->getId()->toRfc4122(), 'unitPriceNet' => '100', 'taxComponentIds' => \array_map(fn (string $code): string => $this->taxId($code), $taxCodes)]],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $this->stringAt($this->json(), 'id');
    }

    private function taxId(string $code): string
    {
        $tax = static::getContainer()->get(TaxComponentRepository::class)->ofCodeInCompany($code, $this->company->getId());
        self::assertNotNull($tax);

        return $tax->getId()->toRfc4122();
    }
}
