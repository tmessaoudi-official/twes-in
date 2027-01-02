<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Vendors\Infrastructure\Purchases;

use App\Module\Purchases\Application\OrderVendor;
use App\Module\Purchases\Application\OrderVendors;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\Repository\VendorRepository;
use App\Shared\Infrastructure\Http\PickerBounds;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/** Answers the purchases module's `OrderVendors` port out of this module. */
final readonly class VendorsForOrders implements OrderVendors
{
    public function __construct(
        private VendorRepository $vendors,
        /** As many as a picker shows, the same as every other picker. */
        #[Autowire(param: PickerBounds::SHOWN)]
        private int $shown,
    ) {
    }

    public function ofId(Company $company, Uuid $id): ?OrderVendor
    {
        $vendor = $this->vendors->ofIdInCompany($id, $company->getId());

        return null === $vendor ? null : self::vendor($vendor);
    }

    public function matching(Company $company, string $words): array
    {
        return \array_map(self::vendor(...), $this->vendors->pick($company->getId(), $words, $this->shown));
    }

    public function named(Company $company, string $words): array
    {
        return $this->vendors->idsNamed($company->getId(), $words);
    }

    public function ofIds(Company $company, array $ids): array
    {
        return \array_map(self::vendor(...), $this->vendors->ofIdsInCompany($ids, $company->getId()));
    }

    public function standingFor(Company $company, array $ids): array
    {
        $standing = [];
        foreach ([] === $ids ? [] : $this->vendors->ofIdsInCompany($ids, $company->getId()) as $vendor) {
            $standing[$vendor->getId()->toRfc4122()] = self::vendor($vendor->standingFor());
        }

        return $standing;
    }

    public function withMergedAway(Company $company, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        // An order sent before a merge names the vendor merged away, and a list may be asked with that id: it stands for
        // the vendor kept.
        $kept = array_values(\array_map(static fn (OrderVendor $vendor): Uuid => $vendor->id, $this->standingFor($company, $ids)));
        $merged = [] === $kept ? [] : $this->vendors->mergedInto($kept, $company->getId());

        return [...$ids, ...$kept, ...\array_map(static fn (Vendor $vendor): Uuid => $vendor->getId(), $merged)];
    }

    private static function vendor(Vendor $vendor): OrderVendor
    {
        $profile = $vendor->getProfile();
        $address = $profile->address;

        return new OrderVendor(
            $vendor->getId(),
            $vendor->getNumber(),
            $profile->name,
            $vendor->isActive(),
            $profile->legalName,
            $profile->identifiers,
            $address->line1,
            $address->line2,
            $address->postalCode,
            $address->city,
            $address->countryCode,
            $profile->email,
            $profile->phone,
            $vendor->getMergedInto()?->getNumber(),
        );
    }
}
