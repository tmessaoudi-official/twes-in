<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Tenancy\Application;

use App\Fiscal\Application\Preset\FiscalPresets;
use App\Shared\Application\Phones\TypedPhones;
use App\Shared\Application\StoredContacts;
use App\Shared\Infrastructure\Intl\LibPhoneNumbers;
use App\Tenancy\Application\Company\ProfileToCheck;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\ValueObject\CompanyProfile;
use App\Tests\Support\FixedPhonePolicy;
use App\Tests\Support\MarkingFiscalPresets;
use App\Tests\Support\ShippedFiscalPresets;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * The company's profile carries no mark a person could take off, so what it says « À vérifier » is judged on every read:
 * its contact, and a registration number kept with a letter its preset only marks (docs/SPEC.md § 7, 2026-11-18 11:25,
 * B75), until the number changes.
 */
final class ProfileToCheckTest extends TestCase
{
    public function testANumberKeptWithALetterThePresetOnlyMarksIsSaidUntilChanged(): void
    {
        $company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $company->reviseProfile(new CompanyProfile(legalName: 'Acme SARL', identifiers: ['matricule_fiscal' => '1234567A/F/M/000'], email: 'contact@acme'), new \DateTimeImmutable());

        self::assertSame(['email'], $this->judge(ShippedFiscalPresets::presets())->of($company), 'the shipped preset marks nothing');

        $judge = $this->judge(MarkingFiscalPresets::of(['vat_code']));
        self::assertSame(['email', ProfileToCheck::IDENTIFIERS], $judge->of($company));

        $company->reviseProfile(new CompanyProfile(legalName: 'Acme SARL', identifiers: ['matricule_fiscal' => '1234567A/A/M/000'], email: 'contact@acme.tn'), new \DateTimeImmutable());
        self::assertSame([], $judge->of($company), 'a number with letters of its set leaves the list');
    }

    private function judge(FiscalPresets $presets): ProfileToCheck
    {
        return new ProfileToCheck(new StoredContacts(new TypedPhones(new LibPhoneNumbers(new IdentityTranslator()), new FixedPhonePolicy())), $presets);
    }
}
