<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Fiscal\Application;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Preset\UnknownFiscalPreset;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Model\Unit;
use App\Fiscal\Domain\ValueObject\TaxFamily;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\NumberingSeries;
use App\Tenancy\Domain\ValueObject\ResetPeriod;
use App\Tests\Support\InMemoryEstablishments;
use App\Tests\Support\InMemoryNumberingSeries;
use App\Tests\Support\InMemoryTaxComponents;
use App\Tests\Support\InMemoryUnits;
use App\Tests\Support\ShippedFiscalPresets;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ProvisionCompanyTest extends TestCase
{
    private InMemoryTaxComponents $components;
    private InMemoryUnits $units;
    private InMemoryEstablishments $establishments;
    private InMemoryNumberingSeries $series;
    private ProvisionCompany $provision;

    protected function setUp(): void
    {
        $this->components = new InMemoryTaxComponents();
        $this->units = new InMemoryUnits();
        $this->establishments = new InMemoryEstablishments();
        $this->series = new InMemoryNumberingSeries();
        $this->provision = new ProvisionCompany(ShippedFiscalPresets::presets(), $this->components, $this->units, $this->establishments, $this->series, ShippedFiscalPresets::scales(), new MockClock('2026-09-13 10:00:00'));
    }

    public function testATunisianCompanyGetsItsPresetsTaxesAndUnits(): void
    {
        $company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());

        $copied = $this->provision->handle($company);

        self::assertSame(['tax components of Acme', 'units of Acme', 'establishments of Acme', 'numbering series of Acme'], $copied);
        $codes = \array_map(static fn (TaxComponent $c) => $c->getCode(), $this->components->ofCompany($company->getId()));
        self::assertSame(['TVA19', 'TVA13', 'TVA7', 'FODEC', 'TIMBRE', 'RS1'], $codes);
        self::assertSame(['C62', 'H87', 'HUR', 'DAY', 'KGM', 'MTR', 'MTK', 'LTR'], \array_map(static fn (Unit $u) => $u->getCode(), $this->units->ofCompany($company->getId())));
    }

    public function testTheCopiedValuesAreThePresetsWithTheirKindsAndFlags(): void
    {
        $company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->provision->handle($company);

        $fodec = $this->components->ofCodeInCompany('FODEC', $company->getId());
        self::assertNotNull($fodec);
        self::assertSame(TaxFamily::Levy, $fodec->getFamily());
        self::assertSame('1.000', $fodec->getRate());
        self::assertTrue($fodec->entersVatBase());
        $stamp = $this->components->ofCodeInCompany('TIMBRE', $company->getId());
        self::assertNotNull($stamp);
        self::assertSame('1.000', $stamp->getAmount());
        self::assertNull($stamp->getRate());
        $withholding = $this->components->ofCodeInCompany('RS1', $company->getId());
        self::assertSame('1000.000', $withholding?->getThreshold());
        self::assertTrue($this->components->ofCodeInCompany('TVA19', $company->getId())?->isDefault());
    }

    public function testNamesAreCopiedInTheCompanysLanguage(): void
    {
        $french = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $english = new Company('Globex', 'TN', 'TND', 'en', 'Africa/Tunis', new \DateTimeImmutable());
        $this->provision->handle($french);
        $this->provision->handle($english);

        $frenchHour = $this->units->ofCodeInCompany('HUR', $french->getId())?->getName();
        $englishHour = $this->units->ofCodeInCompany('HUR', $english->getId())?->getName();
        self::assertNotNull($frenchHour);
        self::assertNotNull($englishHour);
        self::assertNotSame($frenchHour, $englishHour);
    }

    public function testEveryOtherLanguageDocumentsPrintInIsGivenThePresetsNameAndTheCompanysOwnIsTheName(): void
    {
        $company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->provision->handle($company);

        $piece = $this->units->ofCodeInCompany('C62', $company->getId());
        self::assertNotNull($piece);
        self::assertSame('Unité', $piece->getName());
        self::assertSame(['ar' => 'وحدة', 'en' => 'Unit'], $piece->getNames());
        $stamp = $this->components->ofCodeInCompany('TIMBRE', $company->getId());
        self::assertNotNull($stamp);
        self::assertSame('Droit de timbre', $stamp->getName());
        self::assertSame(['ar' => 'معلوم الطابع الجبائي', 'en' => 'Stamp duty'], $stamp->getNames());

        $english = new Company('Globex', 'TN', 'TND', 'en', 'Africa/Tunis', new \DateTimeImmutable());
        $this->provision->handle($english);
        self::assertSame(['ar' => 'وحدة', 'fr' => 'Unité'], $this->units->ofCodeInCompany('C62', $english->getId())?->getNames());
    }

    public function testUnitsAndTaxesFromBeforeNamesByLanguageAreGivenThemOnceKeepingTheCompanysName(): void
    {
        $company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->provision->handle($company);
        $piece = $this->units->ofCodeInCompany('C62', $company->getId());
        $stamp = $this->components->ofCodeInCompany('TIMBRE', $company->getId());
        self::assertNotNull($piece);
        self::assertNotNull($stamp);
        $piece->revise('U', 0, true, 10, new \DateTimeImmutable());
        $own = Unit::create($company, 'BX', 'Boîte', 0, 90, new \DateTimeImmutable());
        $this->units->save($own);
        foreach ([[Unit::class, $piece], [Unit::class, $own], [TaxComponent::class, $stamp]] as [$class, $row]) {
            new \ReflectionProperty($class, 'names')->setValue($row, null);
        }

        self::assertSame(['unit names by language of Acme', 'tax names by language of Acme'], $this->provision->handle($company));

        self::assertSame('U', $piece->getName());
        self::assertSame(['ar' => 'وحدة', 'en' => 'Unit'], $piece->getNames());
        self::assertSame([], $own->getNames());
        self::assertFalse($own->awaitsLanguageNames());
        self::assertSame(['ar' => 'معلوم الطابع الجبائي', 'en' => 'Stamp duty'], $stamp->getNames());

        $piece->revise('U', 0, true, 10, new \DateTimeImmutable(), []);
        self::assertSame([], $this->provision->handle($company));
        self::assertSame([], $piece->getNames());
    }

    public function testAFrenchCompanyGetsTheFrenchRates(): void
    {
        $company = new Company('Dupont', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable());

        $this->provision->handle($company);

        self::assertSame('5.500', $this->components->ofCodeInCompany('TVA5_5', $company->getId())?->getRate());
        self::assertCount(4, $this->components->ofCompany($company->getId()));
    }

    public function testASecondRunCopiesNothingAndKeepsTheCompanysEdits(): void
    {
        $company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->provision->handle($company);
        $stamp = $this->components->ofCodeInCompany('TIMBRE', $company->getId());
        self::assertNotNull($stamp);
        $stamp->revise('Droit de timbre', null, '1.500', null, false, true, true, null, 50, 3, new \DateTimeImmutable());

        self::assertSame([], $this->provision->handle($company));
        self::assertCount(6, $this->components->ofCompany($company->getId()));
        self::assertSame('1.500', $this->components->ofCodeInCompany('TIMBRE', $company->getId())?->getAmount());
    }

    public function testACompanyThatHasUnitsButNoTaxesGetsOnlyTheTaxes(): void
    {
        $company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->units->save(Unit::create($company, 'C62', 'Pièce', 0, 0, new \DateTimeImmutable()));

        self::assertSame(['tax components of Acme', 'establishments of Acme', 'numbering series of Acme'], $this->provision->handle($company));
        self::assertCount(1, $this->units->ofCompany($company->getId()));
    }

    public function testACountryWithNoPresetIsRefusedBeforeAnythingIsWritten(): void
    {
        $company = new Company('Weiss', 'DE', 'EUR', 'de', 'Europe/Berlin', new \DateTimeImmutable());

        try {
            $this->provision->handle($company);
            self::fail('expected UnknownFiscalPreset');
        } catch (UnknownFiscalPreset) {
        }

        self::assertSame([], $this->components->components);
        self::assertSame([], $this->units->units);
        self::assertSame([], $this->establishments->establishments);
        self::assertSame([], $this->series->series);
    }

    public function testACompanyGetsOneDefaultEstablishmentCodedByItsPreset(): void
    {
        $tunisian = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $french = new Company('Dupont', 'FR', 'EUR', 'fr', 'Europe/Paris', new \DateTimeImmutable());
        $this->provision->handle($tunisian);
        $this->provision->handle($french);

        $establishments = $this->establishments->ofCompany($tunisian->getId());
        self::assertCount(1, $establishments);
        self::assertSame('000', $establishments[0]->getCode());
        self::assertSame('Acme', $establishments[0]->getName());
        self::assertTrue($establishments[0]->isDefault());
        self::assertSame('00001', $this->establishments->ofCompany($french->getId())[0]->getCode());
    }

    public function testTheDefaultEstablishmentNumbersEachDocumentTypeThePresetsWay(): void
    {
        $company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->provision->handle($company);

        $series = $this->series->ofCompany($company->getId());
        self::assertSame(
            ['credit_note' => 'AV-{YYYY}-{MM}-{SEQ:5}', 'delivery_note' => 'BL-{YYYY}-{MM}-{SEQ:5}', 'invoice' => 'FAC-{YYYY}-{MM}-{SEQ:5}', 'purchase_order' => 'BCF-{YYYY}-{MM}-{SEQ:5}', 'quote' => 'DEV-{YYYY}-{MM}-{SEQ:5}'],
            array_combine(\array_map(static fn (NumberingSeries $s) => $s->getDocumentType(), $series), \array_map(static fn (NumberingSeries $s) => $s->getFormat(), $series)),
        );
        foreach ($series as $each) {
            self::assertTrue($each->isDefault());
            self::assertSame(1, $each->getNextNumber());
            self::assertSame(ResetPeriod::Yearly, $each->getResetPeriod());
            self::assertSame('000', $each->getEstablishment()->getCode());
        }
    }

    public function testAnEstablishmentAndSeriesAlreadyThereAreLeftAlone(): void
    {
        $company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->provision->handle($company);

        self::assertSame([], $this->provision->handle($company));
        self::assertCount(1, $this->establishments->ofCompany($company->getId()));
        self::assertCount(5, $this->series->ofCompany($company->getId()));
    }

    public function testADocumentTypeThePresetNumbersSinceIsGivenItsSeriesAloneAndTheOthersAreLeftAlone(): void
    {
        $company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->provision->handle($company);
        $quote = array_find($this->series->series, static fn (NumberingSeries $s): bool => 'quote' === $s->getDocumentType());
        self::assertNotNull($quote);
        $this->series->series = array_values(array_filter($this->series->series, static fn (NumberingSeries $s): bool => $s !== $quote));
        $invoice = array_find($this->series->series, static fn (NumberingSeries $s): bool => 'invoice' === $s->getDocumentType());

        self::assertSame(['numbering series of Acme'], $this->provision->handle($company));

        $types = \array_map(static fn (NumberingSeries $s): string => $s->getDocumentType(), $this->series->ofCompany($company->getId()));
        sort($types);
        self::assertSame(['credit_note', 'delivery_note', 'invoice', 'purchase_order', 'quote'], $types);
        self::assertSame($invoice, array_find($this->series->series, static fn (NumberingSeries $s): bool => 'invoice' === $s->getDocumentType()));
    }
}
