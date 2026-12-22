<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use App\Module\Products\Domain\Model\ProductCategory;
use App\Module\Products\Infrastructure\ApiPlatform\State\Processor\CreateProductCategoryProcessor;
use App\Module\Products\Infrastructure\ApiPlatform\State\Processor\ReviseProductCategoryProcessor;
use App\Module\Products\Infrastructure\ApiPlatform\State\Provider\ProductCategoryCollectionProvider;
use App\Shared\Infrastructure\ApiPlatform\Payload\RecordVersion;
use App\Shared\Infrastructure\Validation\Identifier;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A company's product categories, a tree listed flat by name: each row names its parent and says how many
 * subcategories and products it holds. Read with product.read, changed with product.write; a parent that would make a
 * cycle answers 422. A category is deleted through the records engine, which refuses one anything still names.
 */
#[ApiResource(
    shortName: 'ProductCategory',
    operations: [
        new GetCollection(
            uriTemplate: '/companies/{companyId}/product-categories',
            provider: ProductCategoryCollectionProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/product-categories',
            processor: CreateProductCategoryProcessor::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
            denormalizationContext: ['groups' => [self::WRITE]],
            validationContext: ['groups' => [self::WRITE]],
        ),
        new Put(
            uriTemplate: '/companies/{companyId}/product-categories/{categoryId}',
            processor: ReviseProductCategoryProcessor::class,
            security: 'is_granted("ROLE_USER")',
            read: false,
            normalizationContext: ['groups' => [self::READ]],
            denormalizationContext: ['groups' => [self::WRITE, RecordVersion::REVISE]],
            validationContext: ['groups' => [self::WRITE, RecordVersion::REVISE]],
        ),
    ],
)]
final class ProductCategoryResource
{
    public const string READ = 'product_category:read';
    public const string WRITE = 'product_category:write';

    #[ApiProperty(identifier: false, writable: false)]
    #[Groups([self::READ])]
    public ?string $id = null;

    #[Assert\NotBlank(groups: [self::WRITE])]
    #[Assert\Length(max: ProductCategory::NAME_MAX, groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    public string $name = '';

    /** The category this one sits under; null at the top. */
    #[Identifier(groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $parentId = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public int $productCount = 0;

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public int $childCount = 0;

    /** The version read; a revision sends back the one it was opened at, and one saved since answers 409. */
    #[Assert\NotNull(groups: [RecordVersion::REVISE], payload: ['reason' => 'value_required'])]
    #[Assert\Positive(groups: [RecordVersion::REVISE])]
    #[Groups([self::READ, RecordVersion::REVISE])]
    public ?int $version = null;

    /**
     * Whether a delete is offered: never while a product sits under it, and under a subcategory only where the company
     * has its deletes take the links off (records.configuration_links), so the screen offers what the API would do.
     */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public bool $offersDelete = true;

    public static function of(ProductCategory $category, int $productCount, int $childCount, bool $linksCleared): self
    {
        $resource = new self();
        $resource->id = $category->getId()->toRfc4122();
        $resource->version = $category->getVersion();
        $resource->name = $category->getName();
        $resource->parentId = $category->getParent()?->getId()->toRfc4122();
        $resource->productCount = $productCount;
        $resource->childCount = $childCount;
        $resource->offersDelete = 0 === $productCount && (0 === $childCount || $linksCleared);

        return $resource;
    }
}
