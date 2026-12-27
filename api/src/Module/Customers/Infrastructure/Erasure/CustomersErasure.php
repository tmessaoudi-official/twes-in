<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Customers\Infrastructure\Erasure;

use App\Erasure\Application\DeclaresErasure;
use App\Erasure\Application\ErasedRows;
use App\Erasure\Application\ErasureReference;

/**
 * « Clients »: every customer nothing names goes with its contacts and settings; one a document or a credit names is
 * switched off, with its contacts, and so stays in what was issued to it.
 */
final readonly class CustomersErasure implements DeclaresErasure
{
    public function steps(): array
    {
        $customers = ErasedRows::of('customers', 'customer', 'true', 'customers', 'customer')->archiving('archived');

        return [
            $customers,
            $customers->child('contact', 'customer_id'),
            $customers->childByPath('setting', 'level_id', "level = 'customer'"),
        ];
    }

    public function references(): array
    {
        return [ErasureReference::archive('customer', 'merged_into_id', 'customer', 'A customer merged away that a document names stands for the one kept, which stays with it.')];
    }

    public function files(): array
    {
        return [];
    }
}
