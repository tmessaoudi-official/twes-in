<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Export;

use App\ImportExport\Application\Export\DeclaresExport;
use App\ImportExport\Application\Export\ExportQuery;
use App\Module\Products\Domain\Model\ProductCategory;
use App\Module\Products\Domain\Repository\ProductCategoryRepository;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Module\Products\Infrastructure\Import\ProductCategoryImport;
use App\Module\Products\Infrastructure\Module\ProductsModule;
use App\Tenancy\Domain\Model\Company;

/**
 * The categories as a file, under the columns their import reads, so a tree taken out can be corrected in a spreadsheet
 * and brought back. The import finds a category's parent only on an earlier row, so the file lists each category before
 * those under it, and those under one category by name, as the page lists them.
 */
final readonly class ProductCategoryExport implements DeclaresExport
{
    public function __construct(private ProductCategoryImport $columns, private ProductCategoryRepository $categories)
    {
    }

    public function key(): string
    {
        return ProductCategoryImport::KEY;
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
        return $this->columns->subjectFor($company)->keys();
    }

    public function rows(Company $company, ExportQuery $query): iterable
    {
        $under = [];
        foreach ($this->categories->ofCompany($company->getId()) as $category) {
            $under[$category->getParent()?->getId()->toRfc4122() ?? ''][] = $category;
        }
        $columns = $this->columns($company);

        yield from self::branch($under, '', $columns);
    }

    /**
     * @param array<string, list<ProductCategory>> $under   each category's children by name, the top ones under ''
     * @param list<string>                         $columns
     *
     * @return \Generator<int, list<string>>
     */
    private static function branch(array $under, string $parent, array $columns): \Generator
    {
        foreach ($under[$parent] ?? [] as $category) {
            yield \array_map(static fn (string $column): string => match ($column) {
                'name' => $category->getName(),
                'parent' => $category->getParent()?->getName() ?? '',
                default => throw new \LogicException(\sprintf('The categories file has no column "%s".', $column)),
            }, $columns);
            yield from self::branch($under, $category->getId()->toRfc4122(), $columns);
        }
    }
}
