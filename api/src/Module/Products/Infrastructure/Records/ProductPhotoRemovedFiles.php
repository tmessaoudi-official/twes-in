<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Records;

use App\Module\Products\Domain\Model\ProductPhoto;
use App\Module\Products\Domain\Repository\ProductPhotoRepository;
use App\Module\Products\Domain\ValueObject\PhotoSize;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Module\Products\Infrastructure\Module\ProductsModule;
use App\Records\Application\RemovedFiles\DeclaresRemovedFiles;
use App\Records\Application\RemovedFiles\RemovedFile;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** A product's photos taken off, named by the photo as sent and the product, put back by the photos' own restore. */
final readonly class ProductPhotoRemovedFiles implements DeclaresRemovedFiles
{
    public function __construct(private ProductPhotoRepository $photos, private UrlGeneratorInterface $urls)
    {
    }

    public function kind(): string
    {
        return 'product_photo';
    }

    public function permission(): string
    {
        return ProductPermission::WRITE;
    }

    public function module(): string
    {
        return ProductsModule::KEY;
    }

    public function restoreRoute(): string
    {
        return 'api_product_photo_restore';
    }

    public function stillUndoable(Company $company, \DateTimeImmutable $now, \DateInterval $window): array
    {
        return array_values(array_filter(\array_map(function (ProductPhoto $photo) use ($company, $window): ?RemovedFile {
            $removedAt = $photo->getRemovedAt();
            $undoableUntil = $photo->getUndoableUntil($window);
            if (null === $removedAt || null === $undoableUntil) {
                return null;
            }
            $product = $photo->getProduct();

            return new RemovedFile($photo->getId(), $this->kind(), $photo->file(PhotoSize::Original)->getOriginalName(), $product->getId(), $product->getDetails()->name, $removedAt, $undoableUntil, $this->urls->generate($this->restoreRoute(), [
                'companyId' => $company->getId()->toRfc4122(),
                'productId' => $product->getId()->toRfc4122(),
                'photoId' => $photo->getId()->toRfc4122(),
            ]));
        }, $this->photos->stillUndoable($company->getId(), $now, $window))));
    }
}
