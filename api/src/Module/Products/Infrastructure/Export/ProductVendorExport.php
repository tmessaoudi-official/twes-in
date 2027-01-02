<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Export;

use App\ImportExport\Application\Export\AlsoNeeds;
use App\ImportExport\Application\Export\ExportQuery;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Model\ProductBarcode;
use App\Module\Products\Domain\ValueObject\BarcodeRole;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Module\Products\Infrastructure\Import\ProductVendorImport;
use App\Module\Products\Infrastructure\Module\ProductsModule;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Infrastructure\Module\VendorsModule;
use App\Tenancy\Domain\Model\Company;

/**
 * Who each product of the list is bought from, under the columns the import reads: a row for each vendor of each product
 * and, when that vendor gave it several codes, for each code. The columns come from the import, so a reader who may not
 * read costs is given no code column at all, and one row for each vendor. A product bought from nobody has no row: the
 * file says who sells what, and the products' own file already lists it.
 */
final readonly class ProductVendorExport implements AlsoNeeds
{
    public function __construct(private ProductVendorImport $columns, private ProductsListed $products)
    {
    }

    public function key(): string
    {
        return ProductVendorImport::KEY;
    }

    public function permission(): string
    {
        return ProductPermission::READ;
    }

    public function module(): string
    {
        return ProductsModule::KEY;
    }

    public function alsoNeeds(): array
    {
        return [VendorsModule::KEY];
    }

    public function columns(Company $company): array
    {
        return $this->columns->subjectFor($company)->keys();
    }

    public function rows(Company $company, ExportQuery $query): iterable
    {
        $columns = $this->columns($company);
        $withCodes = \in_array('vendor_code', $columns, true);
        foreach ($this->products->each($company, $query) as $product) {
            foreach ($product->getVendors() as $vendor) {
                foreach ($withCodes ? self::codesOf($product, $vendor) : [''] as $code) {
                    yield \array_map(static fn (string $column): string => match ($column) {
                        'product_reference' => $product->getReference(),
                        'vendor_number' => $vendor->getNumber(),
                        'vendor_code' => $code,
                        default => throw new \LogicException(\sprintf('The file of who sells what has no column "%s".', $column)),
                    }, $columns);
                }
            }
        }
    }

    /** @return non-empty-list<string> the codes this vendor gives the product, or one blank when it gave none */
    private static function codesOf(Product $product, Vendor $vendor): array
    {
        $codes = array_values(\array_map(
            static fn (ProductBarcode $held): string => $held->getCode(),
            array_filter($product->getBarcodes(), static fn (ProductBarcode $held): bool => BarcodeRole::Supplier === $held->getRole() && true === $held->getSupplier()?->getId()->equals($vendor->getId())),
        ));

        return [] === $codes ? [''] : $codes;
    }
}
