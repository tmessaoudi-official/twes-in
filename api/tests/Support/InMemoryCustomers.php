<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\Repository\CustomerRepository;
use App\Module\Customers\Domain\ValueObject\CustomerSearch;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use Symfony\Component\Uid\Uuid;

final class InMemoryCustomers implements CustomerRepository
{
    /** @var list<Customer> */
    public array $customers = [];

    public function ofCompany(Uuid $companyId): array
    {
        $mine = array_values(array_filter($this->customers, static fn (Customer $c) => $c->getCompany()->getId()->equals($companyId)));
        usort($mine, static fn (Customer $a, Customer $b) => $a->getNumber() <=> $b->getNumber());

        return $mine;
    }

    /** Narrows as the database does, but for the creation day; sorts by number only, which is all the unit tests ask for. */
    public function search(Uuid $companyId, CustomerSearch $search, PageRequest $page): Page
    {
        $found = array_values(array_filter($this->ofCompany($companyId), static function (Customer $c) use ($search): bool {
            $profile = $c->getProfile();
            $address = $profile->billingAddress;
            $text = InMemorySearch::finds($search->text, $c->getNumber(), [$profile->name, $profile->legalName, $profile->email, $address->line1, $address->postalCode, $address->city, ...array_values($profile->identifiers)]);

            return $text
                && ([] === $search->kinds || \in_array($profile->kind, $search->kinds, true))
                && ([] === $search->groups || \in_array($c->getGroup()?->getId()->toRfc4122(), \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $search->groups), true))
                && ([] === $search->regimes || \in_array($c->getTaxRegime()->getCode(), $search->regimes, true))
                && (null === $search->active || $c->isActive() === $search->active)
                && (null === $search->toCheck || null === $search->checkScope || ($c->getCheckMark()->marked || [] !== $c->checkReasons($search->checkScope)) === $search->toCheck);
        }));

        return new Page(\array_slice($found, $page->offset(), $page->size), \count($found), $page);
    }

    public function pick(Uuid $companyId, string $words, int $limit): array
    {
        $found = array_values(array_filter($this->ofCompany($companyId), static function (Customer $c) use ($words): bool {
            $profile = $c->getProfile();
            $address = $profile->billingAddress;

            return $c->isActive() && InMemorySearch::finds($words, $c->getNumber(), [$profile->name, $profile->legalName, $profile->email, $address->line1, $address->postalCode, $address->city, ...array_values($profile->identifiers)]);
        }));
        usort($found, static fn (Customer $a, Customer $b): int => $a->getNumber() <=> $b->getNumber());

        return \array_slice($found, 0, $limit);
    }

    public function idsShownAs(Uuid $companyId, string $words): array
    {
        $shown = array_filter($this->ofCompany($companyId), static fn (Customer $c): bool => '' !== $words && InMemorySearch::finds($words, '', [$c->standingFor()->getProfile()->name]));

        return array_values(\array_map(static fn (Customer $c): Uuid => $c->getId(), $shown));
    }

    public function ofIdsInCompany(array $ids, Uuid $companyId): array
    {
        $wanted = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids);

        return array_values(array_filter($this->ofCompany($companyId), static fn (Customer $c): bool => \in_array($c->getId()->toRfc4122(), $wanted, true)));
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?Customer
    {
        foreach ($this->ofCompany($companyId) as $customer) {
            if ($customer->getId()->equals($id)) {
                return $customer;
            }
        }

        return null;
    }

    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?Customer
    {
        return $this->ofIdInCompany($id, $companyId);
    }

    public function ofNumberInCompany(string $number, Uuid $companyId): ?Customer
    {
        foreach ($this->ofCompany($companyId) as $customer) {
            if ($customer->getNumber() === $number) {
                return $customer;
            }
        }

        return null;
    }

    public function lockedOfNumberInCompany(string $number, Uuid $companyId): ?Customer
    {
        return $this->ofNumberInCompany($number, $companyId);
    }

    public function countInGroup(Uuid $groupId): int
    {
        return \count(array_filter($this->customers, static fn (Customer $c) => !$c->isMergedAway() && true === $c->getGroup()?->getId()->equals($groupId)));
    }

    public function save(Customer $customer): void
    {
        if (!\in_array($customer, $this->customers, true)) {
            $this->customers[] = $customer;
        }
    }
}
