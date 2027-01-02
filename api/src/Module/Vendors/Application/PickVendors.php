<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Vendors\Application;

use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\Repository\VendorRepository;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * The few vendors a person means while typing in a form (docs/SPEC.md § 7, 2026-09-17, ruling 3), in the shape an
 * expense starts from: what the vendor is usually paid in days, and the category its expenses usually go to. The
 * expense form used to be handed every vendor of the company before it was filled in at all.
 */
final readonly class PickVendors
{
    /** @param int $shown what a picker shows at once, the operator's `app.pickers.shown` */
    public function __construct(private VendorRepository $vendors, private int $shown)
    {
    }

    /**
     * @return list<array{id: string, number: string, name: string, paymentTermsDays: int|null, defaultExpenseCategoryId: string|null}>
     */
    public function matching(Company $company, string $words): array
    {
        return \array_map(self::row(...), $this->vendors->pick($company->getId(), $words, $this->shown));
    }

    /**
     * The same rows for vendors already named. A RETIRED vendor is answered here and left out of `matching`: an
     * expense recorded last year still names who it was paid to, but nobody records a new one against them.
     * Every id is answered, never a picker's first few; how many one question may name is bounded where it is read
     * (`AskedIds`).
     *
     * @param list<Uuid> $ids
     *
     * @return list<array{id: string, number: string, name: string, paymentTermsDays: int|null, defaultExpenseCategoryId: string|null}>
     */
    public function byIds(Company $company, array $ids): array
    {
        return \array_map(self::row(...), $this->vendors->ofIdsInCompany($ids, $company->getId()));
    }

    /** @return array{id: string, number: string, name: string, paymentTermsDays: int|null, defaultExpenseCategoryId: string|null} */
    private static function row(Vendor $vendor): array
    {
        $profile = $vendor->getProfile();

        return [
            'id' => $vendor->getId()->toRfc4122(),
            'number' => $vendor->getNumber(),
            'name' => $profile->name,
            'paymentTermsDays' => $profile->paymentTermsDays,
            'defaultExpenseCategoryId' => $profile->defaultExpenseCategoryId?->toRfc4122(),
        ];
    }
}
