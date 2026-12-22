<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Infrastructure\Scheduler\MarkKeptCustomerContactsEveryNight;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Infrastructure\Scheduler\MarkKeptVendorContactsEveryNight;
use App\Settings\Application\PhoneSettings;
use App\Settings\Domain\Model\Setting;
use App\Settings\Domain\ValueObject\SettingAddress;
use App\Tenancy\Domain\Model\Company;
use App\Texts\Domain\Model\TextOverride;
use App\Texts\Domain\ValueObject\TextAddress;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The « À vérifier » notes the API writes on a record: in the language of whoever sent the file or saved the form, and in
 * the words the company gave them in « Textes », wherever they are written, a worker, a form or the night.
 */
final class CheckNoteWordingTest extends ApiTestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        $this->createUser('sales@twes.local', 'password-1234', $this->company, ['customer.read', 'customer.write', 'vendor.read', 'vendor.write'], 'member');
        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    #[DataProvider('languages')]
    public function testANoteAnImportLeavesIsInTheLanguageOfWhoeverSentTheFile(string $language, string $note): void
    {
        $this->importFile($this->path('/import-jobs/customers'), 'customers.csv', "number,name,kind,email\nCLI-0001,Leila,individual,leila\n", ['mode' => 'create'], ['HTTP_ACCEPT_LANGUAGE' => $language]);

        $this->assertImportStands();
        self::assertSame($note, $this->customerNote());
    }

    /** @return iterable<string, array{string, string}> */
    public static function languages(): iterable
    {
        yield 'French' => ['fr', "Adresse e-mail du fichier\u{a0}: «\u{a0}leila\u{a0}», mis de côté\u{a0}: ce n’est pas une adresse e-mail."];
        yield 'English' => ['en', 'E-mail address in the file: “leila”, set aside: it is not an e-mail address.'];
        yield 'Arabic' => ['ar', 'البريد الإلكتروني في الملف: « leila »، تُرك جانبًا: ليس عنوان بريد إلكتروني.'];
    }

    public function testANoteAnImportLeavesTakesTheCompanysOwnWords(): void
    {
        $this->word('set_aside.line', '%label% à revoir (%value%)');
        $this->word('column.email', 'Courriel');

        $this->importFile($this->path('/import-jobs/customers'), 'customers.csv', "number,name,kind,email\nCLI-0001,Leila,individual,leila\n", ['mode' => 'create']);

        $this->assertImportStands();
        self::assertSame('Courriel à revoir (leila)', $this->customerNote());
    }

    public function testANoteASavedFormLeavesTakesTheCompanysOwnWords(): void
    {
        $this->em()->persist(new Setting(SettingAddress::platform(), PhoneSettings::OUTSIDE_RANGES, PhoneSettings::KEEP, self::heldNow()));
        $this->word('doubt.phone', 'Rappeler le %value%');
        $this->word('doubt.contact_phone', 'Rappeler %name% au %value%');

        $this->postJson($this->path('/customers'), ['number' => 'CLI-0001', 'kind' => 'individual', 'name' => 'Leila', 'identifiers' => [], 'taxRegime' => 'standard', 'phone' => '11 111 111', 'defaultTaxComponentIds' => [], 'isActive' => true]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('Rappeler le +216 11111111', $this->customerNote());

        $this->postJson($this->path('/customers/'.$this->customer()->getId()->toRfc4122().'/contacts'), ['firstName' => 'Sami', 'lastName' => null, 'email' => null, 'phone' => '11 111 112', 'isPrimary' => false]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame("Rappeler le +216 11111111\nRappeler Sami au +216 11111112", $this->customerNote());

        $this->postJson($this->path('/vendors'), ['number' => 'FRN-0001', 'name' => 'Sotumag', 'identifiers' => [], 'phone' => '11 111 113', 'isActive' => true]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('Rappeler le +216 11111113', $this->vendorNote());
    }

    public function testANoteTheNightLeavesTakesTheCompanysOwnWords(): void
    {
        $this->word('kept.line', '%label% à corriger (%value%)');
        $company = $this->company->getId()->toRfc4122();
        $this->postJson($this->path('/customers'), ['number' => 'CLI-0001', 'kind' => 'individual', 'name' => 'Leila', 'identifiers' => [], 'taxRegime' => 'standard', 'defaultTaxComponentIds' => [], 'isActive' => true]);
        self::assertResponseStatusCodeSame(201);
        $this->postJson($this->path('/vendors'), ['number' => 'FRN-0001', 'name' => 'Sotumag', 'identifiers' => [], 'isActive' => true]);
        self::assertResponseStatusCodeSame(201);
        $this->em()->getConnection()->executeStatement("UPDATE customer SET email = 'leila' WHERE company_id = ?", [$company]);
        $this->em()->getConnection()->executeStatement("UPDATE vendor SET email = 'sotumag' WHERE company_id = ?", [$company]);
        $this->em()->clear();

        static::getContainer()->get(MarkKeptCustomerContactsEveryNight::class)();
        static::getContainer()->get(MarkKeptVendorContactsEveryNight::class)();

        self::assertSame('Adresse e-mail à corriger (leila)', $this->customerNote());
        self::assertSame('Adresse e-mail à corriger (sotumag)', $this->vendorNote());
    }

    /** The company's own words for a text of the notes, in French. */
    private function word(string $key, string $value): void
    {
        $company = $this->em()->find(Company::class, $this->company->getId());
        $this->em()->persist(new TextOverride($company, new TextAddress('fr', 'imports', $key), $value, 'shipped', self::heldNow()));
        $this->em()->flush();
    }

    private function customerNote(): ?string
    {
        return $this->customer()->getCheckMark()->note;
    }

    private function vendorNote(): ?string
    {
        $this->em()->clear();
        $vendor = $this->em()->getRepository(Vendor::class)->findOneBy(['number' => 'FRN-0001']);
        self::assertInstanceOf(Vendor::class, $vendor);

        return $vendor->getCheckMark()->note;
    }

    private function customer(): Customer
    {
        $this->em()->clear();
        $customer = $this->em()->getRepository(Customer::class)->findOneBy(['number' => 'CLI-0001']);
        self::assertInstanceOf(Customer::class, $customer);

        return $customer;
    }

    private function path(string $rest): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122().$rest;
    }
}
