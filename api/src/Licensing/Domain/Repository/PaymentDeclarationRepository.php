<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Domain\Repository;

use App\Licensing\Domain\Model\PaymentDeclaration;
use Symfony\Component\Uid\Uuid;

interface PaymentDeclarationRepository
{
    public function ofId(Uuid $id): ?PaymentDeclaration;

    /** The declaration, held until the transaction ends and read afresh: a decision is taken on what it is now. */
    public function lockedOfId(Uuid $id): ?PaymentDeclaration;

    /** The company's declaration waiting for a decision, if it has one: only ever one at a time. */
    public function openOfCompany(Uuid $companyId): ?PaymentDeclaration;

    /**
     * The company's declarations, newest first.
     *
     * @return list<PaymentDeclaration>
     */
    public function ofCompany(Uuid $companyId, int $limit): array;

    /**
     * Every declaration waiting for a decision, oldest first: the operator answers them in the order they came.
     *
     * @return list<PaymentDeclaration>
     */
    public function waiting(): array;

    /**
     * Where the hold of the payment each of the named companies is waiting on starts, by company id.
     *
     * @param list<Uuid> $companyIds
     *
     * @return array<string, \DateTimeImmutable>
     */
    public function openHeldSince(array $companyIds): array;

    public function save(PaymentDeclaration $declaration): void;
}
