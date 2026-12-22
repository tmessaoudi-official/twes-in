<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Domain\Model;

use App\Module\Products\Domain\Exception\InvalidProductCategory;
use App\Shared\Domain\Service\CompanyOwned;
use App\Shared\Domain\Service\TypedText;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Products a company files together (docs/SPEC.md § 4 product_category), in a tree: a category may sit under another
 * of its company, never under itself or one of its own subcategories. The articles chain reads a category's defaults
 * between the company's and the product's own.
 */
#[ORM\Entity]
#[ORM\Table(name: 'product_category')]
#[ORM\Index(name: 'idx_product_category_company', columns: ['company_id'])]
#[ORM\Index(name: 'idx_product_category_parent', columns: ['parent_id'])]
#[ORM\UniqueConstraint(name: 'uniq_product_category_company_name', columns: ['company_id', 'name'])]
class ProductCategory implements CompanyOwned
{
    public const int NAME_MAX = 120;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\Column(length: self::NAME_MAX)]
    private string $name;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'parent_id', nullable: true)]
    private ?ProductCategory $parent = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /** Doctrine counts each save, so an editor of an older version is told rather than overwriting it. */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $version = 1;

    private function __construct(Company $company, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7();
        $this->company = $company;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /** @throws InvalidProductCategory */
    public static function create(Company $company, string $name, ?self $parent, \DateTimeImmutable $now): self
    {
        $category = new self($company, $now);
        $category->name = self::name($name);
        $category->parent = $category->parentOfThisCompany($parent);

        return $category;
    }

    /**
     * @return list<string> the fields that changed
     *
     * @throws InvalidProductCategory
     */
    public function revise(string $name, ?self $parent, \DateTimeImmutable $now): array
    {
        $name = self::name($name);
        $parent = $this->parentOfThisCompany($parent);
        // One met twice sits under itself already: nothing goes under it, and the walk ends.
        $met = [$this->id->toRfc4122() => true];
        for ($above = $parent; null !== $above; $above = $above->parent) {
            $id = $above->id->toRfc4122();
            if (isset($met[$id])) {
                throw new InvalidProductCategory('parentId', 'A category never sits under itself or under one of its own subcategories.', 'under_itself');
            }
            $met[$id] = true;
        }

        $changed = $name === $this->name ? [] : ['name'];
        if ($parent?->id->toRfc4122() !== $this->parent?->id->toRfc4122()) {
            $changed[] = 'parentId';
        }
        if ([] !== $changed) {
            $this->name = $name;
            $this->parent = $parent;
            $this->updatedAt = $now;
        }

        return $changed;
    }

    private function parentOfThisCompany(?self $parent): ?self
    {
        if (null !== $parent && !$parent->company->getId()->equals($this->company->getId())) {
            throw new InvalidProductCategory('parentId', 'A category sits under a category of its own company.', 'unknown_choice');
        }

        return $parent;
    }

    private static function name(string $name): string
    {
        $name = TypedText::trimmed($name);
        if ('' === $name) {
            throw new InvalidProductCategory('name', 'A product category is named.', 'value_required');
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            throw new InvalidProductCategory('name', \sprintf('A product category is named in 1 to %d characters.', self::NAME_MAX), 'invalid_text', ['max' => self::NAME_MAX]);
        }

        return $name;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }
}
