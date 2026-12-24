<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Domain\Repository;

use App\Tenancy\Domain\Model\Membership;
use Symfony\Component\Uid\Uuid;

interface MembershipRepository
{
    /** @return list<Membership> at most $limit of them, by company name */
    public function ofUser(Uuid $userId, int $limit): array;

    /** @return list<Membership> every member of one company, oldest first */
    public function ofCompany(Uuid $companyId): array;

    /**
     * Every member of one company, each row held until the transaction ends and read again as it stands once held: what
     * a change decides on when it depends on who else is a member, such as the owner a company always keeps.
     *
     * @return list<Membership>
     */
    public function lockedOfCompany(Uuid $companyId): array;

    /**
     * Every membership of these users, each with its company and role: one query for a whole page of accounts.
     *
     * @param list<Uuid> $userIds
     *
     * @return list<Membership>
     */
    public function ofUsers(array $userIds): array;

    /** @return list<Uuid> the companies this user belongs to, by id alone, so an account about to go is asked for too */
    public function companyIdsOf(Uuid $userId): array;

    /**
     * The owners of these companies, oldest first, each with its user: one query for a whole page of a list, where
     * asking per company would be one per row.
     *
     * @param list<Uuid> $companyIds
     *
     * @return list<Membership>
     */
    public function ownersOfCompanies(array $companyIds): array;

    public function ofUserInCompany(Uuid $userId, Uuid $companyId): ?Membership;

    /**
     * The company a sign-in opens: the one pinned, else the one last used, else the first by name
     * (docs/SPEC.md § 7, 2026-09-25 09:03). Null only for a person who belongs to none.
     */
    public function toOpenAtSignIn(Uuid $userId): ?Membership;

    /**
     * How many members of this company hold each role, keyed by the role's RFC 4122 identifier. A role nobody
     * holds is absent rather than zero; read it with a `?? 0`.
     *
     * One query for the whole list: asking per role would be one query per row of the roles screen.
     *
     * @return array<string, int>
     */
    public function countByRole(Uuid $companyId): array;

    /**
     * The addresses of the members of this company holding that role, at most $limit of them, oldest first.
     * A refusal names people rather than counting them, so someone reading it knows whom to move.
     *
     * @return list<string>
     */
    public function holdersOfRole(Uuid $companyId, Uuid $roleId, int $limit): array;

    /**
     * Whether any company this user belongs to insists on a second factor.
     *
     * A predicate rather than a walk over `ofUser()`, which takes a limit: a cap that quietly stopped short
     * would answer "no second factor needed" for a user who does need one.
     */
    public function anyCompanyRequiresMfa(Uuid $userId): bool;

    /**
     * Whether this user holds one of these roles, by name, in any company: a predicate for the same reason.
     *
     * @param list<string> $roleNames
     */
    public function holdsAnyRoleNamed(Uuid $userId, array $roleNames): bool;

    public function save(Membership $membership): void;

    public function remove(Membership $membership): void;
}
