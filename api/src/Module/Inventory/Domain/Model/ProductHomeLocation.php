<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Domain\Model;

use App\Module\Inventory\Domain\Exception\InvalidStockLocation;
use App\Module\Products\Domain\Model\Product;
use App\Shared\Domain\Service\CompanyOwned;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Where a product normally lives, in one establishment (docs/SPEC.md row 101): the shelf a receipt proposes, so a
 * person putting goods away is not asked the same question every time. A product may be kept at several places of one
 * establishment, in order, the first its main home; most have none. A home is a convenience, never a rule about where
 * stock may sit, and nothing refuses a movement to another location.
 *
 * The establishment is stored beside the location rather than read through it, because a product's homes are read and
 * ordered per establishment: its main home in Tunis and another in Sfax. The two are kept in step by the constructor,
 * which is the only way one is made. What is unique is the place: a product is at home there once.
 */
#[ORM\Entity]
#[ORM\Table(name: 'product_home_location')]
#[ORM\Index(name: 'idx_product_home_company', columns: ['company_id'])]
#[ORM\Index(name: 'idx_product_home_location', columns: ['location_id'])]
#[ORM\Index(name: 'idx_product_home_order', columns: ['product_id', 'establishment_id', 'position'])]
#[ORM\UniqueConstraint(name: 'uniq_product_home_place', columns: ['product_id', 'location_id'])]
class ProductHomeLocation implements CompanyOwned
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(name: 'product_id', nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    /** What the order runs within; always the location's own, as nothing changes a home's location. */
    #[ORM\ManyToOne(targetEntity: Establishment::class)]
    #[ORM\JoinColumn(name: 'establishment_id', nullable: false, onDelete: 'CASCADE')]
    private Establishment $establishment;

    /**
     * Deleted with the location rather than left pointing at nothing: a home whose shelf is gone is not a home, and
     * the location itself refuses to go while it holds stock or children, so this cannot quietly lose a real place.
     */
    #[ORM\ManyToOne(targetEntity: StockLocation::class)]
    #[ORM\JoinColumn(name: 'location_id', nullable: false, onDelete: 'CASCADE')]
    private StockLocation $location;

    /** 0 is the main home; the others follow. Rewritten for the whole list at once, so it is not unique in the database. */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $position;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    private function __construct(Product $product, StockLocation $location, int $position, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7();
        $this->company = $location->getCompany();
        $this->product = $product;
        $this->establishment = $location->getEstablishment();
        $this->location = $location;
        $this->position = $position;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /** @throws InvalidStockLocation when the product is not this company's */
    public static function at(Product $product, StockLocation $location, int $position, \DateTimeImmutable $now): self
    {
        if (!$product->getCompany()->getId()->equals($location->getCompany()->getId())) {
            throw new InvalidStockLocation('productId', 'A product is given a home among its own company’s locations.', 'invalid_location');
        }

        return new self($product, $location, $position, $now);
    }

    /** @return bool whether anything changed */
    public function placeAt(int $position, \DateTimeImmutable $now): bool
    {
        if ($position === $this->position) {
            return false;
        }
        $this->position = $position;
        $this->updatedAt = $now;

        return true;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function isMain(): bool
    {
        return 0 === $this->position;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function getProduct(): Product
    {
        return $this->product;
    }

    public function getEstablishment(): Establishment
    {
        return $this->establishment;
    }

    public function getLocation(): StockLocation
    {
        return $this->location;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
