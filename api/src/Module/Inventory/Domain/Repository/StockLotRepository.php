<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Domain\Repository;

use App\Module\Inventory\Domain\Model\StockLot;
use Symfony\Component\Uid\Uuid;

interface StockLotRepository
{
    public function save(StockLot $lot): void;

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?StockLot;

    /**
     * The lot, its row held until the current transaction ends and read again under that hold, so a release and a
     * correction of its date are decided one after the other. Taken inside a transaction only.
     */
    public function heldOfIdInCompany(Uuid $id, Uuid $companyId): ?StockLot;

    /** The product's lot under that code, exactly as written. */
    public function ofCode(Uuid $productId, string $code): ?StockLot;

    /** @return list<StockLot> every lot of the product, by code */
    public function ofProduct(Uuid $productId): array;

    /** @return list<string> the codes of the product's lots, read before their locks: no lot is kept as it then stood */
    public function codesOf(Uuid $productId, Uuid $companyId): array;

    /**
     * Holds a lot of a product until the current transaction ends, by its code, so the lot need not exist yet: two
     * receipts of one new serial number at two sites then run one after the other, and the second finds the first's
     * piece in stock instead of both finding none. Taken inside a transaction only, before the stock is locked.
     */
    public function lock(Uuid $productId, string $code): void;
}
