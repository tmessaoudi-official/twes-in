<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Tenancy\Application;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Shared\Application\Phones\TypedPhones;
use App\Shared\Infrastructure\Intl\LibPhoneNumbers;
use App\Tenancy\Application\Establishment\EstablishmentCodeTaken;
use App\Tenancy\Application\Establishment\EstablishmentDetails;
use App\Tenancy\Application\Establishment\EstablishmentNotFound;
use App\Tenancy\Application\Establishment\ManageEstablishments;
use App\Tenancy\Domain\Exception\InvalidEstablishment;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Model\NumberingSeries;
use App\Tenancy\Domain\ValueObject\NumberFormat;
use App\Tests\Support\FakeTransactions;
use App\Tests\Support\InMemoryAuditTrail;
use App\Tests\Support\InMemoryEstablishments;
use App\Tests\Support\InMemoryNumberingSeries;
use App\Tests\Support\InMemoryRecordVersions;
use App\Tests\Support\InMemoryTaxComponents;
use App\Tests\Support\InMemoryUnits;
use App\Tests\Support\ShippedFiscalPresets;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\IdentityTranslator;

final class ManageEstablishmentsTest extends TestCase
{
    private InMemoryEstablishments $establishments;
    private InMemoryNumberingSeries $series;
    private InMemoryAuditTrail $audit;
    private ManageEstablishments $manage;
    private ProvisionCompany $provision;
    private Company $company;

    protected function setUp(): void
    {
        $clock = new MockClock('2026-09-13 10:00:00');
        $this->establishments = new InMemoryEstablishments();
        $this->series = new InMemoryNumberingSeries();
        $transactions = new FakeTransactions();
        $this->audit = new InMemoryAuditTrail($transactions);
        $this->provision = new ProvisionCompany(ShippedFiscalPresets::presets(), new InMemoryTaxComponents(), new InMemoryUnits(), $this->establishments, $this->series, ShippedFiscalPresets::scales(), $clock);
        $this->manage = new ManageEstablishments($this->establishments, $this->series, ShippedFiscalPresets::presets(), $this->audit, $clock, $transactions, new InMemoryRecordVersions(), $phones = new TypedPhones(new LibPhoneNumbers(new IdentityTranslator()), new \App\Tests\Support\FixedPhonePolicy()), new \App\Shared\Application\StoredContacts($phones), new \App\Tenancy\Application\Numbering\NumbersAlreadyGiven([], $this->series, $clock));
        $this->company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->provision->handle($this->company);
    }

    public function testACodeIsShapedTheWayTheCompanysPresetSays(): void
    {
        self::assertSame('^[0-9]{3}$', $this->manage->codePattern($this->company));

        try {
            $this->manage->create($this->company, self::details('12', 'Agence'), null);
            self::fail('A two-digit code was accepted in Tunisia.');
        } catch (InvalidEstablishment $refused) {
            self::assertSame('code', $refused->field);
        }
        self::assertCount(1, $this->manage->list($this->company));
    }

    public function testANewEstablishmentNumbersEachDocumentTheWayTheDefaultOneDoes(): void
    {
        $default = $this->manage->list($this->company)[0];
        $invoices = $this->seriesOf($default, 'invoice');
        $invoices->revise(new NumberFormat('F{EST}{YY}-{SEQ:4}'), $invoices->getResetPeriod(), 40, new \DateTimeImmutable());

        $sfax = $this->manage->create($this->company, self::details('001', 'Agence de Sfax', city: 'Sfax'), null);

        self::assertFalse($sfax->isDefault());
        self::assertSame('Sfax', $sfax->getCity());
        self::assertSame(['credit_note', 'delivery_note', 'invoice', 'purchase_order', 'quote'], \array_map(static fn (NumberingSeries $s): string => $s->getDocumentType(), $this->seriesOfEstablishment($sfax)));
        $copy = $this->seriesOf($sfax, 'invoice');
        self::assertSame('F{EST}{YY}-{SEQ:4}', $copy->getFormat());
        self::assertSame(1, $copy->getNextNumber());
        self::assertTrue($copy->isDefault());
        self::assertSame('F00126-0001', $copy->preview(new \DateTimeImmutable('2026-09-13')));
        self::assertSame('establishment.created', $this->audit->entries[0]->action);
    }

    public function testANewEstablishmentGetsItsCodeInTheNumbersItCopiedWhenTheyHadNone(): void
    {
        $default = $this->manage->list($this->company)[0];
        $invoices = $this->seriesOf($default, 'invoice');
        $invoices->revise(new NumberFormat('FAC-{YYYY}-{SEQ:5}'), $invoices->getResetPeriod(), 1, new \DateTimeImmutable());

        $sfax = $this->manage->create($this->company, self::details('001', 'Agence de Sfax', city: 'Sfax'), null);

        // Two sites counting from 1 under a format without a site code would both issue FAC-2026-00001: the second refused at issue.
        $day = new \DateTimeImmutable('2026-09-13');
        $copy = $this->seriesOf($sfax, 'invoice');
        self::assertSame('{EST}-FAC-{YYYY}-{SEQ:5}', $copy->getFormat());
        self::assertSame('001-FAC-2026-00001', $copy->preview($day));
        self::assertNotSame($invoices->preview($day), $copy->preview($day));
        self::assertSame('FAC-{YYYY}-{SEQ:5}', $invoices->getFormat(), 'the first site keeps the numbers it has');
    }

    public function testTwoEstablishmentsOfOneCompanyCannotShareACode(): void
    {
        $this->expectException(EstablishmentCodeTaken::class);
        $this->manage->create($this->company, self::details('000', 'Again'), null);
    }

    public function testACodeCannotBeRevisedIntoAnotherEstablishmentsCode(): void
    {
        $sfax = $this->manage->create($this->company, self::details('001', 'Agence de Sfax'), null);

        $this->expectException(EstablishmentCodeTaken::class);
        $this->manage->revise($this->company, $sfax->getId(), self::details('000', 'Agence de Sfax'), null);
    }

    public function testAnotherEstablishmentBecomesTheDefaultInItsPredecessorsPlace(): void
    {
        $head = $this->manage->list($this->company)[0];
        $sfax = $this->manage->create($this->company, self::details('001', 'Agence de Sfax'), null);

        $this->manage->revise($this->company, $sfax->getId(), self::details('001', 'Agence de Sfax', isDefault: true), null);

        self::assertTrue($sfax->isDefault());
        self::assertFalse($head->isDefault());
    }

    public function testACodeFreezesOnceADocumentCarriesANumberFromTheEstablishment(): void
    {
        $head = $this->manage->list($this->company)[0];
        self::assertFalse($this->manage->isCodeLocked($this->company, $head));

        $this->seriesOf($head, 'delivery_note')->allocate(new \DateTimeImmutable('2026-09-13'), new \DateTimeImmutable());

        self::assertTrue($this->manage->isCodeLocked($this->company, $head));
        try {
            $this->manage->revise($this->company, $head->getId(), self::details('002', 'Acme', isDefault: true), null);
            self::fail('The code printed on a numbered document was changed.');
        } catch (InvalidEstablishment $refused) {
            self::assertSame('code', $refused->field);
        }
        self::assertSame('000', $head->getCode());

        $this->manage->revise($this->company, $head->getId(), self::details('000', 'Siège social', isDefault: true), null);
        self::assertSame('Siège social', $head->getName());
    }

    /** A format may hold by hand the code another establishment takes later: said where the code is typed, not at an issue. */
    public function testACodeThatWouldMakeTwoSeriesPrintTheSameNumbersIsRefused(): void
    {
        $sousse = $this->manage->create($this->company, self::details('003', 'Agence de Sousse'), null);
        $invoices = $this->seriesOf($sousse, 'invoice');
        $invoices->revise(new NumberFormat(str_replace('{EST}', '002', $invoices->getFormat())), $invoices->getResetPeriod(), 1, new \DateTimeImmutable());
        $sfax = $this->manage->create($this->company, self::details('004', 'Agence de Sfax'), null);

        foreach ([
            'a new one' => fn () => $this->manage->create($this->company, self::details('002', 'Agence de Bizerte'), null),
            'one given another code' => fn () => $this->manage->revise($this->company, $sfax->getId(), self::details('002', 'Agence de Sfax'), null),
        ] as $case => $write) {
            try {
                $write();
                self::fail($case.' took a code that repeats another establishment\'s numbers');
            } catch (InvalidEstablishment $refused) {
                self::assertSame('code', $refused->field, $case);
                self::assertSame('establishment_numbers_shared', $refused->reason, $case);
                self::assertSame(['format' => $invoices->getFormat(), 'establishment' => '003'], $refused->params, $case);
            }
        }
        self::assertSame('004', $sfax->getCode());
        self::assertSame('005', $this->manage->revise($this->company, $sfax->getId(), self::details('005', 'Agence de Sfax'), null)->getCode(), 'a code nobody wrote is free');
    }

    public function testTheDefaultCannotStepDownWithoutASuccessor(): void
    {
        $head = $this->manage->list($this->company)[0];

        try {
            $this->manage->revise($this->company, $head->getId(), self::details('000', 'Acme'), null);
            self::fail('The company was left without a default establishment.');
        } catch (InvalidEstablishment $refused) {
            self::assertSame('isDefault', $refused->field);
        }
        self::assertTrue($head->isDefault());
    }

    /** One switched off leaves the choices and comes back; its journal says so, and nothing else changed. */
    public function testAnEstablishmentIsSwitchedOffAndOnAgain(): void
    {
        $sfax = $this->manage->create($this->company, self::details('001', 'Agence de Sfax'), null);
        self::assertTrue($sfax->isActive(), 'one just opened is in use');

        $this->manage->revise($this->company, $sfax->getId(), self::details('001', 'Agence de Sfax', isActive: false), null);
        self::assertFalse($sfax->isActive());
        self::assertSame(['fields' => ['isActive']], $this->audit->entries[1]->changes);

        $this->manage->revise($this->company, $sfax->getId(), self::details('001', 'Agence de Sfax', isActive: true), null);
        self::assertTrue($sfax->isActive());
    }

    /** What names no establishment takes the default one, which is therefore always in use. */
    public function testTheDefaultEstablishmentIsNeverSwitchedOff(): void
    {
        $head = $this->manage->list($this->company)[0];
        $sfax = $this->manage->create($this->company, self::details('001', 'Agence de Sfax'), null);

        foreach ([
            'the default' => fn () => $this->manage->revise($this->company, $head->getId(), self::details('000', 'Acme', isDefault: true, isActive: false), null),
            'one taking the role switched off' => fn () => $this->manage->revise($this->company, $sfax->getId(), self::details('001', 'Agence de Sfax', isDefault: true, isActive: false), null),
            'a new one taking the role switched off' => fn () => $this->manage->create($this->company, self::details('002', 'Agence de Bizerte', isDefault: true, isActive: false), null),
        ] as $case => $write) {
            try {
                $write();
                self::fail($case.' was switched off');
            } catch (InvalidEstablishment $refused) {
                self::assertSame(['isActive', 'default_active'], [$refused->field, $refused->reason], $case);
            }
        }
        self::assertTrue($head->isDefault());
        self::assertTrue($head->isActive());
        self::assertTrue($sfax->isActive());

        $this->manage->revise($this->company, $sfax->getId(), self::details('001', 'Agence de Sfax', isActive: false), null);
        $this->manage->revise($this->company, $sfax->getId(), self::details('001', 'Agence de Sfax', isDefault: true), null);
        self::assertTrue($sfax->isDefault(), 'switched on and made the default in one save');
    }

    public function testARevisionIsAuditedOnlyWhenItChangesSomething(): void
    {
        $head = $this->manage->list($this->company)[0];

        $this->manage->revise($this->company, $head->getId(), self::details('000', 'Acme', isDefault: true), null);
        $this->manage->revise($this->company, $head->getId(), self::details('000', 'Siège', postalCode: '1000', isDefault: true), null);

        self::assertCount(1, $this->audit->entries);
        self::assertSame('establishment.revised', $this->audit->entries[0]->action);
        self::assertSame(['fields' => ['name', 'postalCode']], $this->audit->entries[0]->changes);
    }

    public function testAnotherCompanysEstablishmentIsNotFound(): void
    {
        $globex = new Company('Globex', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $this->provision->handle($globex);
        $theirs = $this->manage->list($globex)[0];

        $this->expectException(EstablishmentNotFound::class);
        $this->manage->revise($this->company, $theirs->getId(), self::details('009', 'Hijacked', isDefault: true), null);
    }

    private static function details(string $code, string $name, ?string $city = null, ?string $postalCode = null, bool $isDefault = false, bool $isActive = true): EstablishmentDetails
    {
        return new EstablishmentDetails($code, $name, null, null, $postalCode, $city, null, null, $isDefault, $isActive);
    }

    /** @return list<NumberingSeries> */
    private function seriesOfEstablishment(Establishment $establishment): array
    {
        return array_values(array_filter($this->series->ofCompany($this->company->getId()), static fn (NumberingSeries $s): bool => $s->getEstablishment() === $establishment));
    }

    private function seriesOf(Establishment $establishment, string $documentType): NumberingSeries
    {
        foreach ($this->seriesOfEstablishment($establishment) as $series) {
            if ($series->getDocumentType() === $documentType) {
                return $series;
            }
        }
        self::fail("no $documentType series");
    }
}
