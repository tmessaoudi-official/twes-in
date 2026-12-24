<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Domain\Repository;

use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\AccountSearch;
use App\Identity\Domain\ValueObject\Email;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use Symfony\Component\Uid\Uuid;

interface UserRepository
{
    public function ofId(Uuid $id): ?User;

    /**
     * The account read again under a row lock, held until the caller's transaction ends: what spends a second factor
     * reads it this way, so two requests racing for one code take turns and the second sees it spent.
     */
    public function lockedOfId(Uuid $id): ?User;

    public function ofEmail(Email $email): ?User;

    /**
     * One page of the accounts the platform's operators list, narrowed and sorted in the database.
     *
     * @return Page<User>
     */
    public function search(AccountSearch $search, PageRequest $page): Page;

    /**
     * The accounts that run the platform, in address order: who hears of what a company declares.
     *
     * @return list<User>
     */
    public function platformOperators(): array;

    /**
     * The id of every account, in creation order: what ending every session after a breach walks, an account at a time.
     *
     * @return list<Uuid>
     */
    public function everyId(): array;

    /**
     * Every account holding an authenticator secret, pending or in force: what a key rotation reseals.
     *
     * @return list<User>
     */
    public function withTotpSecret(): array;

    /**
     * The accounts whose deletion is final by now, the moment told passed, or $days after it was asked where none was
     * kept, oldest request first: what the nightly run deletes.
     *
     * @return list<User>
     */
    public function deletionsDue(\DateTimeImmutable $now, int $days): array;

    /** Deletes the account; what is only its own (sessions, factors, memberships) goes with it in the database. */
    public function remove(User $user): void;

    /** Makes the user and every change to it durable. */
    public function save(User $user): void;
}
