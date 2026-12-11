<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Module\Vendors\Application;

use App\Module\Vendors\Application\PickVendors;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\InMemoryVendors;
use PHPUnit\Framework\TestCase;

/** The vendor picker's lookup by id, what an expense or a list's filter needs to name what it already holds. */
final class PickVendorsTest extends TestCase
{
    /** A list's filter names every vendor its address holds: the lookup by id answers each one, never a picker's worth. */
    public function testEveryNamedVendorIsResolvedByIdNotOnlyAPickersWorth(): void
    {
        $company = new Company('Atelier', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $vendors = new InMemoryVendors();
        $now = new \DateTimeImmutable('2026-12-03');
        $ids = [];
        for ($n = 1; $n <= 25; ++$n) {
            $vendor = Vendor::create($company, \sprintf('FRN-%04d', $n), new VendorProfile('Fournisseur '.$n), $now);
            $vendors->save($vendor);
            $ids[] = $vendor->getId();
        }

        self::assertCount(25, new PickVendors($vendors, 20)->byIds($company, $ids));
    }

    /** What a picker shows at once is the operator's `app.pickers.shown`, below the old twenty or above it. */
    public function testAPickerShowsAsManyAsTheOperatorSays(): void
    {
        $company = new Company('Atelier', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $vendors = new InMemoryVendors();
        $now = new \DateTimeImmutable('2026-12-03');
        for ($n = 1; $n <= 30; ++$n) {
            $vendors->save(Vendor::create($company, \sprintf('FRN-%04d', $n), new VendorProfile('Fournisseur '.$n), $now));
        }

        self::assertCount(7, new PickVendors($vendors, 7)->matching($company, 'Fournisseur'));
        self::assertCount(25, new PickVendors($vendors, 25)->matching($company, 'Fournisseur'));
    }
}
