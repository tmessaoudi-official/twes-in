<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Vendors\Infrastructure\Erasure;

use App\Erasure\Application\DeclaresErasure;
use App\Erasure\Application\ErasedRows;
use App\Erasure\Application\ErasureReference;

/**
 * « Fournisseurs »: every vendor nothing names goes; one an expense, an order, a movement or a past cost names is switched
 * off, and so stays in the books and the stock's history.
 */
final readonly class VendorsErasure implements DeclaresErasure
{
    public function steps(): array
    {
        return [ErasedRows::of('vendors', 'vendor', 'true', 'vendors', 'vendor')->archiving('archived')];
    }

    public function references(): array
    {
        return [ErasureReference::archive('vendor', 'merged_into_id', 'vendor', 'A vendor merged away that an expense names stands for the one kept, which stays with it.')];
    }

    public function files(): array
    {
        return [];
    }
}
