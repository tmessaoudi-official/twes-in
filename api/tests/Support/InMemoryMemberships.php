<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\MembershipRepository;
use Symfony\Component\Uid\Uuid;

final class InMemoryMemberships implements MembershipRepository
{
    /** @var list<Membership> */
    private array $memberships = [];

    public function holdsAnyRoleNamed(Uuid $userId, array $roleNames): bool
    {
        foreach ($this->memberships as $membership) {
            if ($membership->getUser()->getId()->equals($userId) && \in_array($membership->getRole()->getName(), $roleNames, true)) {
                return true;
            }
        }

        return false;
    }

    public function anyCompanyRequiresMfa(Uuid $userId): bool
    {
        foreach ($this->memberships as $membership) {
            if ($membership->getUser()->getId()->equals($userId) && $membership->getCompany()->isMfaRequired()) {
                return true;
            }
        }

        return false;
    }

    public function ofUser(Uuid $userId, int $limit): array
    {
        $found = array_values(array_filter($this->memberships, static fn (Membership $m) => $m->getUser()->getId()->equals($userId)));
        usort($found, static fn (Membership $a, Membership $b): int => [$a->getCompany()->getName(), $a->getCompany()->getId()->toRfc4122()] <=> [$b->getCompany()->getName(), $b->getCompany()->getId()->toRfc4122()]);

        return \array_slice($found, 0, $limit);
    }

    /** As the Doctrine query orders them: the pin, then the latest use (never used last), then the name. */
    public function toOpenAtSignIn(Uuid $userId): ?Membership
    {
        $found = $this->ofUser($userId, \PHP_INT_MAX);
        usort($found, static fn (Membership $a, Membership $b): int => [!$a->isOpenedAtSignIn(), null === $a->getLastUsedAt(), -($a->getLastUsedAt()?->getTimestamp() ?? 0)]
            <=> [!$b->isOpenedAtSignIn(), null === $b->getLastUsedAt(), -($b->getLastUsedAt()?->getTimestamp() ?? 0)]);

        return $found[0] ?? null;
    }

    public function ofCompany(Uuid $companyId): array
    {
        return array_values(array_filter($this->memberships, static fn (Membership $m) => $m->getCompany()->getId()->equals($companyId)));
    }

    public function lockedOfCompany(Uuid $companyId): array
    {
        return $this->ofCompany($companyId);
    }

    public function ofUsers(array $userIds): array
    {
        $wanted = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $userIds);

        return array_values(array_filter($this->memberships, static fn (Membership $m) => \in_array($m->getUser()->getId()->toRfc4122(), $wanted, true)));
    }

    public function companyIdsOf(Uuid $userId): array
    {
        return \array_map(static fn (Membership $m): Uuid => $m->getCompany()->getId(), $this->ofUsers([$userId]));
    }

    public function ownersOfCompanies(array $companyIds): array
    {
        $wanted = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $companyIds);

        return array_values(array_filter($this->memberships, static fn (Membership $m) => Role::OWNER === $m->getRole()->getName() && \in_array($m->getCompany()->getId()->toRfc4122(), $wanted, true)));
    }

    public function ofUserInCompany(Uuid $userId, Uuid $companyId): ?Membership
    {
        foreach ($this->memberships as $membership) {
            if ($membership->getUser()->getId()->equals($userId) && $membership->getCompany()->getId()->equals($companyId)) {
                return $membership;
            }
        }

        return null;
    }

    public function countByRole(Uuid $companyId): array
    {
        $counts = [];
        foreach ($this->ofCompany($companyId) as $membership) {
            $key = $membership->getRole()->getId()->toRfc4122();
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return $counts;
    }

    public function holdersOfRole(Uuid $companyId, Uuid $roleId, int $limit): array
    {
        $held = array_filter($this->ofCompany($companyId), static fn (Membership $m): bool => $m->getRole()->getId()->equals($roleId));
        $emails = \array_map(static fn (Membership $m): string => (string) $m->getUser()->getEmail(), array_values($held));

        return \array_slice($emails, 0, $limit);
    }

    public function save(Membership $membership): void
    {
        if (!\in_array($membership, $this->memberships, true)) {
            $this->memberships[] = $membership;
        }
    }

    public function remove(Membership $membership): void
    {
        $this->memberships = array_values(array_filter($this->memberships, static fn (Membership $m) => $m !== $membership));
    }
}
