<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\Repository\VendorRepository;
use App\Module\Vendors\Domain\ValueObject\VendorSearch;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use Symfony\Component\Uid\Uuid;

final class InMemoryVendors implements VendorRepository
{
    /** @var list<Vendor> */
    public array $vendors = [];

    public function ofCompany(Uuid $companyId): array
    {
        $mine = array_values(array_filter($this->vendors, static fn (Vendor $v) => $v->getCompany()->getId()->equals($companyId)));
        usort($mine, static fn (Vendor $a, Vendor $b) => $a->getNumber() <=> $b->getNumber());

        return $mine;
    }

    /** Narrows as the database does, but for the creation day; sorts by number only, which is all the unit tests ask for. */
    public function search(Uuid $companyId, VendorSearch $search, PageRequest $page): Page
    {
        $found = array_values(array_filter($this->ofCompany($companyId), static function (Vendor $v) use ($search): bool {
            $profile = $v->getProfile();
            $address = $profile->address;

            return InMemorySearch::finds($search->text, $v->getNumber(), [$profile->name, $profile->legalName, $profile->email, $address->line1, $address->postalCode, $address->city, ...array_values($profile->identifiers)])
                && (null === $search->active || $v->isActive() === $search->active)
                && (null === $search->termsAtLeast || (null !== $profile->paymentTermsDays && $profile->paymentTermsDays >= $search->termsAtLeast))
                && (null === $search->termsAtMost || (null !== $profile->paymentTermsDays && $profile->paymentTermsDays <= $search->termsAtMost))
                && (null === $search->toCheck || ($v->getCheckMark()->marked || [] !== $v->checkReasons()) === $search->toCheck);
        }));

        return new Page(\array_slice($found, $page->offset(), $page->size), \count($found), $page);
    }

    public function pick(Uuid $companyId, string $words, int $limit): array
    {
        $found = array_values(array_filter($this->ofCompany($companyId), static function (Vendor $v) use ($words): bool {
            $profile = $v->getProfile();

            return $v->isActive() && InMemorySearch::finds($words, $v->getNumber(), [$profile->name, $profile->legalName, $profile->email]);
        }));

        return \array_slice($found, 0, $limit);
    }

    public function idsNamed(Uuid $companyId, string $words): array
    {
        $named = array_filter(
            $this->ofCompany($companyId),
            static fn (Vendor $v): bool => null === $v->getMergedInto() && mb_strlen(trim($words)) >= 3 && InMemorySearch::finds($words, '', [$v->getProfile()->name]),
        );

        return array_values(\array_map(static fn (Vendor $v): Uuid => $v->getId(), $named));
    }

    public function ofIdsInCompany(array $ids, Uuid $companyId): array
    {
        return array_values(array_filter(
            $this->ofCompany($companyId),
            static fn (Vendor $v): bool => \in_array($v->getId()->toRfc4122(), \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids), true),
        ));
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?Vendor
    {
        foreach ($this->ofCompany($companyId) as $vendor) {
            if ($vendor->getId()->equals($id)) {
                return $vendor;
            }
        }

        return null;
    }

    public function mergedInto(array $ids, Uuid $companyId): array
    {
        return array_values(array_filter($this->ofCompany($companyId), static function (Vendor $vendor) use ($ids): bool {
            $kept = $vendor->getMergedInto();

            return null !== $kept && array_any($ids, static fn (Uuid $id): bool => $id->equals($kept->getId()));
        }));
    }

    public function ofNumberInCompany(string $number, Uuid $companyId): ?Vendor
    {
        foreach ($this->ofCompany($companyId) as $vendor) {
            if ($vendor->getNumber() === $number) {
                return $vendor;
            }
        }

        return null;
    }

    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?Vendor
    {
        return $this->ofIdInCompany($id, $companyId);
    }

    public function lockedOfNumberInCompany(string $number, Uuid $companyId): ?Vendor
    {
        return $this->ofNumberInCompany($number, $companyId);
    }

    public function save(Vendor $vendor): void
    {
        if (!\in_array($vendor, $this->vendors, true)) {
            $this->vendors[] = $vendor;
        }
    }
}
