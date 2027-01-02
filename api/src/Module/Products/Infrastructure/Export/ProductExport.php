<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Export;

use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\ImportExport\Application\Export\DeclaresExport;
use App\ImportExport\Application\Export\ExportQuery;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Module\Products\Infrastructure\Import\ProductImport;
use App\Module\Products\Infrastructure\Import\ProductInFile;
use App\Module\Products\Infrastructure\Module\ProductsModule;
use App\Tenancy\Domain\Model\Company;

/**
 * The products list as a file, under the columns the import reads (docs/SPEC.md § 7, row 60), so what a company exports
 * it can correct in a spreadsheet and bring back. The import offers `cost_price` only to whoever may read costs
 * (`product.cost.read`), and the file takes its columns from it, so a reader without that permission is given no cost
 * column at all rather than an empty one. Where a product lies and its reorder point are left to the stock list: they
 * are the inventory's to say, and an import reads a file that does not carry them. Of a product's codes, the
 * unit's, one pack's and one supplier go out, that supplier's own code only to whoever may read costs; its further codes
 * are not in the file.
 */
final readonly class ProductExport implements DeclaresExport
{
    /** Columns the inventory answers, which this module cannot read without asking it for each product. */
    private const array STOCK_COLUMNS = ['home_location', 'reorder_point'];

    public function __construct(
        private ProductImport $columns,
        private ProductsListed $products,
        private TaxComponentRepository $taxes,
    ) {
    }

    public function key(): string
    {
        return ProductImport::KEY;
    }

    public function permission(): string
    {
        return ProductPermission::READ;
    }

    public function module(): string
    {
        return ProductsModule::KEY;
    }

    public function columns(Company $company): array
    {
        return array_values(array_diff($this->columns->subjectFor($company)->keys(), self::STOCK_COLUMNS));
    }

    public function rows(Company $company, ExportQuery $query): iterable
    {
        $columns = $this->columns($company);
        $codes = [];
        foreach ($this->taxes->ofCompany($company->getId()) as $tax) {
            $codes[$tax->getId()->toRfc4122()] = $tax->getCode();
        }

        foreach ($this->products->each($company, $query) as $product) {
            yield \array_map(static fn (string $column): string => ProductInFile::cell($product, $column, $codes), $columns);
        }
    }
}
