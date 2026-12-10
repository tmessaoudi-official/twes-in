<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Export;

use App\Fiscal\Application\CurrencyScales;
use App\ImportExport\Application\Export\AlsoAsks;
use App\ImportExport\Application\Export\ExportQuery;
use App\ImportExport\Application\Export\WritesAmounts;
use App\Module\Inventory\Application\Valuation\ValueStock;
use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Module\Inventory\Infrastructure\Module\InventoryModule;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Shared\Application\Spreadsheet\FileAmounts;
use App\Tenancy\Domain\Model\Company;

/**
 * What the stock is worth as a file, as its screen shows it: one row per product, by reference, the value at the
 * currency's decimals, the unit cost at the four a cost is kept to, and the stock counted apart, estimated or with no
 * known cost, so the file says why a value is what it is. Read with the stock and with what it cost, as the screen is.
 */
final readonly class StockValuationExport implements WritesAmounts, AlsoAsks
{
    public function __construct(private ValueStock $value, private CurrencyScales $scales)
    {
    }

    public function key(): string
    {
        return 'stock-valuation';
    }

    public function permission(): string
    {
        return StockPermission::READ;
    }

    public function alsoAsks(): array
    {
        return [ProductPermission::COST_READ];
    }

    public function module(): string
    {
        return InventoryModule::KEY;
    }

    public function columns(Company $company): array
    {
        return ['product_reference', 'product', 'unit_code', 'quantity', 'unit_cost', 'value', 'estimated_quantity', 'unvalued_quantity'];
    }

    public function amountColumns(): array
    {
        return ['value'];
    }

    public function rows(Company $company, ExportQuery $query): iterable
    {
        $amounts = new FileAmounts($this->scales->of($company->getCurrency()));
        foreach ($this->value->handle($company)->lines as $line) {
            yield [
                $line->productReference,
                $line->productName,
                $line->unitCode,
                $line->quantity,
                $line->unitCost ?? '',
                $amounts->written($line->value),
                $line->estimatedQuantity,
                $line->unvaluedQuantity,
            ];
        }
    }
}
