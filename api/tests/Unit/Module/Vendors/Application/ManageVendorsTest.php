<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Vendors\Application;

use App\Fiscal\Application\Preset\DoubtedNumbers;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Infrastructure\Preset\TranslatedDoubtedNumbers;
use App\Module\Vendors\Application\ManageVendors;
use App\Module\Vendors\Application\VendorInput;
use App\Module\Vendors\Application\VendorNotFound;
use App\Module\Vendors\Application\VendorNumberTaken;
use App\Module\Vendors\Domain\Exception\InvalidVendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Shared\Application\Phones\TypedPhones;
use App\Shared\Domain\Model\PostalAddress;
use App\Shared\Infrastructure\Intl\LibPhoneNumbers;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemoryExpenseCategoryDirectory;
use App\Tests\Support\InMemoryRecordVersions;
use App\Tests\Support\InMemoryVendors;
use App\Tests\Support\MarkingFiscalPresets;
use App\Tests\Support\ShippedFiscalPresets;
use App\Tests\Support\ShippedTextsInForce;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\IdentityTranslator;

final class ManageVendorsTest extends TestCase
{
    private InMemoryAuditTrail $audit;
    private ManageVendors $manage;
    /** @var \Closure(FiscalPresets): ManageVendors */
    private \Closure $manageWith;
    private Company $company;
    private Company $globex;

    protected function setUp(): void
    {
        $transactions = new FakeTransactions();
        $this->audit = new InMemoryAuditTrail($transactions);
        $this->manageWith = fn (FiscalPresets $presets): ManageVendors => new ManageVendors(new InMemoryVendors(), $presets, $this->audit, new MockClock('2026-09-15 09:00:00'), new InMemoryExpenseCategoryDirectory(), $transactions, new InMemoryRecordVersions(), new TypedPhones(new LibPhoneNumbers(new IdentityTranslator()), new \App\Tests\Support\FixedPhonePolicy()), new DoubtedNumbers(new TranslatedDoubtedNumbers(new IdentityTranslator())), new ShippedTextsInForce());
        $this->manage = ($this->manageWith)(ShippedFiscalPresets::presets());
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->globex = new Company('Globex', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
    }

    public function testADomesticVendorNeedNotCarryThePresetsRegistrationNumbers(): void
    {
        $vendor = $this->manage->create($this->company, $this->input('FRN-0001', new VendorProfile('Sotumag', address: new PostalAddress(city: 'Tunis', countryCode: 'TN'))), null);

        self::assertSame('FRN-0001', $vendor->getNumber());
        self::assertSame([], $vendor->getProfile()->identifiers);
        self::assertSame([ManageVendors::ENTITY_TYPE, ManageVendors::CREATED, []], [$this->audit->entries[0]->entityType, $this->audit->entries[0]->action, $this->audit->entries[0]->changes]);
    }

    public function testTheRegistrationNumbersAVendorCarriesAreThePresetsInTheirShape(): void
    {
        $this->manage->create($this->company, $this->input('FRN-0001', new VendorProfile('Sotumag', identifiers: ['matricule_fiscal' => '1234567A/B/M/000'])), null);

        foreach ([
            'identifiers.matricule_fiscal' => ['matricule_fiscal' => '1234'],
            'identifiers.siret' => ['siret' => '12345678900011'],
        ] as $field => $identifiers) {
            try {
                $this->manage->create($this->company, $this->input('FRN-0002', new VendorProfile('Autre', identifiers: $identifiers)), null);
                self::fail("$field was accepted");
            } catch (InvalidVendor $refused) {
                self::assertSame($field, $refused->field);
            }
        }
    }

    public function testANumberIsTheCompanysToChooseOnce(): void
    {
        $first = $this->manage->create($this->company, $this->input('FRN-0001'), null);
        $second = $this->manage->create($this->company, $this->input('FRN-0002'), null);
        $this->manage->create($this->globex, $this->input('FRN-0001'), null);

        $this->manage->revise($this->company, $first->getId(), $this->input(' FRN-0001 '), null);
        $this->expectException(VendorNumberTaken::class);
        try {
            $this->manage->create($this->company, $this->input('FRN-0001 '), null);
        } finally {
            try {
                $this->manage->revise($this->company, $second->getId(), $this->input('FRN-0001'), null);
                self::fail('a revision took another vendor’s number');
            } catch (VendorNumberTaken) {
            }
        }
    }

    public function testANumberOutOfShapeIsRefused(): void
    {
        $this->expectExceptionObject(new InvalidVendor('number', '"-FRN" is not a vendor number: 1 to 32 letters, digits, dots, dashes, slashes or underscores.'));

        $this->manage->create($this->company, $this->input('-FRN'), null);
    }

    public function testARevisionIsAuditedOnlyWhenItChangesSomething(): void
    {
        $vendor = $this->manage->create($this->company, $this->input('FRN-0001'), null);

        $this->manage->revise($this->company, $vendor->getId(), $this->input('FRN-0001'), null);
        self::assertCount(1, $this->audit->entries);

        $this->manage->revise($this->company, $vendor->getId(), $this->input('FRN-0009', new VendorProfile('Sotumag', iban: 'TN5910006035183598478831'), false), null);
        self::assertSame([ManageVendors::REVISED, ['fields' => ['number', 'iban', 'isActive']]], [$this->audit->entries[1]->action, $this->audit->entries[1]->changes]);
        self::assertFalse($vendor->isActive());
    }

    public function testAnotherCompanysVendorIsNotFound(): void
    {
        $theirs = $this->manage->create($this->globex, $this->input('FRN-0001'), null);

        self::assertSame([], $this->manage->list($this->company));
        $this->expectException(VendorNotFound::class);
        $this->manage->revise($this->company, $theirs->getId(), $this->input('FRN-0001'), null);
    }

    /**
     * A vendor's matricule kept with a VAT code outside its set, where the preset says so (docs/SPEC.md § 7, 2026-11-18
     * 11:25, B75), marks it « À vérifier » once; the shipped preset refuses it.
     */
    public function testANumberThePresetKeepsWithALetterOutsideItsSetMarksTheVendor(): void
    {
        $doubted = new VendorProfile('Sotumag', identifiers: ['matricule_fiscal' => '1234567A/F/M/000']);
        try {
            $this->manage->create($this->company, $this->input('FRS-0009', $doubted), null);
            self::fail('The shipped preset kept a VAT code outside its set.');
        } catch (InvalidVendor $refused) {
            self::assertSame(['identifiers.matricule_fiscal', 'identifier_part'], [$refused->field, $refused->reason]);
        }
        $manage = ($this->manageWith)(MarkingFiscalPresets::of(['vat_code']));

        $vendor = $manage->create($this->company, $this->input('FRS-0009', $doubted), null);
        self::assertSame([true, 'doubt.identifier'], [$vendor->getCheckMark()->marked, $vendor->getCheckMark()->note]);
        $manage->revise($this->company, $vendor->getId(), $this->input('FRS-0009', $doubted), null);
        self::assertSame('doubt.identifier', $vendor->getCheckMark()->note, 'the same number adds no second line');
    }

    private function input(string $number, ?VendorProfile $profile = null, bool $isActive = true): VendorInput
    {
        return new VendorInput($number, $profile ?? new VendorProfile('Sotumag'), $isActive);
    }
}
