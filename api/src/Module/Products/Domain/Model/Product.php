<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Domain\Model;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Model\Unit;
use App\Module\Products\Domain\Exception\InvalidProduct;
use App\Module\Products\Domain\ValueObject\BarcodeLine;
use App\Module\Products\Domain\ValueObject\MarginKept;
use App\Module\Products\Domain\ValueObject\PriceReview;
use App\Module\Products\Domain\ValueObject\ProductCheckReason;
use App\Module\Products\Domain\ValueObject\ProductCheckScope;
use App\Module\Products\Domain\ValueObject\ProductDetails;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Shared\Domain\Service\CompanyOwned;
use App\Shared\Domain\Service\TypedText;
use App\Shared\Domain\ValueObject\CheckMark;
use App\Tenancy\Domain\Model\Company;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Something a company sells (docs/SPEC.md § 4 product). Its reference is the company's to choose and unique in it;
 * its unit and its category are the company's too. Once anything names it, a document, a movement or a price list,
 * it is deactivated rather than deleted; nothing naming it, it is deleted and may be put back.
 */
#[ORM\Entity]
#[ORM\Table(name: 'product')]
#[ORM\Index(name: 'idx_product_company', columns: ['company_id'])]
#[ORM\Index(name: 'idx_product_unit', columns: ['unit_id'])]
#[ORM\Index(name: 'idx_product_category', columns: ['category_id'])]
#[ORM\Index(name: 'idx_product_substitution_group', columns: ['company_id', 'substitution_group'])]
#[ORM\UniqueConstraint(name: 'uniq_product_company_reference', columns: ['company_id', 'reference'])]
class Product implements CompanyOwned
{
    public const string REFERENCE = '/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,31}$/D';

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\Column(length: 32)]
    private string $reference;

    #[ORM\Column(length: ProductDetails::NAME_MAX)]
    private string $name;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(length: 16, enumType: ProductKind::class)]
    private ProductKind $kind;

    /** The group of products that replace this one, as the company names it; the products carry it, nothing else holds it. */
    #[ORM\Column(length: ProductDetails::GROUP_MAX, nullable: true)]
    private ?string $substitutionGroup = null;

    /** How its stock is told apart; `none` until someone says otherwise, and only before its first movement. */
    #[ORM\Column(length: 8, enumType: ProductTracking::class, options: ['default' => 'none'])]
    private ProductTracking $tracking;

    #[ORM\ManyToOne(targetEntity: Unit::class)]
    #[ORM\JoinColumn(name: 'unit_id', nullable: false)]
    private Unit $unit;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4)]
    private string $unitPriceNet;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $costPrice = null;

    /**
     * The cost the price was set against, kept while a cost that moved under the price waits for someone to adjust the
     * price or keep it (PriceReview); null when the price and the cost agree.
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $priceReviewCost = null;

    /**
     * The price a cost moved away when the price followed it (the company's setting), kept while the price is the one
     * the follow set, so « Annuler » puts back that price and no other; null once the price moves again.
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $priceFollowedFrom = null;

    /**
     * The cost the price put aside by a follow was set against, kept beside it, so a company that asks it reopens the
     * review when that price is put back; null with it.
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $priceFollowedCost = null;

    /** Whether the price put aside by a follow was one a file could not reach, which is to check again once it is back. */
    #[ORM\Column(options: ['default' => false])]
    private bool $priceFollowedNotReached = false;

    #[ORM\ManyToOne(targetEntity: ProductCategory::class)]
    #[ORM\JoinColumn(name: 'category_id', nullable: true)]
    private ?ProductCategory $category = null;

    /**
     * The codes it answers to (docs/SPEC.md § 7, 2026-09-22 11:05), written only through `replaceBarcodes`.
     *
     * @var Collection<int, ProductBarcode>
     */
    #[ORM\OneToMany(targetEntity: ProductBarcode::class, mappedBy: 'product', cascade: ['persist', 'detach'], orphanRemoval: true)]
    private Collection $barcodes;

    /**
     * The vendors it is bought from, written only through `replaceVendors` and the supplier codes.
     *
     * @var Collection<int, ProductVendor>
     */
    #[ORM\OneToMany(targetEntity: ProductVendor::class, mappedBy: 'product', cascade: ['persist', 'detach'], orphanRemoval: true)]
    private Collection $vendors;

    /** @var list<string> the company's tax components a new line for this product starts with */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '[]'])]
    private array $defaultTaxComponentIds = [];

    /** @var array<string, string|int|float|bool> values by the company's custom field keys, checked by ManageProducts */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '{}'])]
    private array $customFields = [];

    #[ORM\Column]
    private bool $isActive = true;

    /** « À vérifier » as a person set it, on the form or through a file's row. */
    #[ORM\Column(options: ['default' => false])]
    private bool $toCheck = false;

    #[ORM\Column(length: CheckMark::NOTE_MAX, nullable: true)]
    private ?string $checkNote = null;

    /** A price of nothing is meant, not missing: said once, and forgotten when the price is no longer nothing. */
    #[ORM\Column(options: ['default' => false])]
    private bool $zeroPriceIntended = false;

    /** Given its company's default unit by a file that named none, until someone names one. */
    #[ORM\Column(options: ['default' => false])]
    private bool $unitToConfirm = false;

    /** Created by a file with no stock of its own known, until a count finds what is there. */
    #[ORM\Column(options: ['default' => false])]
    private bool $toCount = false;

    /** Priced from a file's price taxes included that no net price reaches, kept at the nearest, until a price is set. */
    #[ORM\Column(options: ['default' => false])]
    private bool $priceNotReached = false;

    /**
     * The product this one was merged into, which lists and pickers show in its place; written by the records engine,
     * which also switches it off, and emptied again by « Annuler la fusion ».
     */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'merged_into_id', nullable: true)]
    private ?Product $mergedInto = null;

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
        $this->barcodes = new ArrayCollection();
        $this->vendors = new ArrayCollection();
        // Set here, not as the property's default: Doctrine's lazy ghosts skip defaults naming another class.
        $this->tracking = ProductTracking::None;
    }

    /**
     * @param list<Uuid> $defaultTaxComponentIds
     *
     * @throws InvalidProduct
     */
    public static function create(Company $company, string $reference, ProductDetails $details, Unit $unit, ?ProductCategory $category, array $defaultTaxComponentIds, \DateTimeImmutable $now): self
    {
        $product = new self($company, $now);
        $product->reference = self::reference($reference);
        $product->apply($details);
        $product->unit = $product->unitOfThisCompany($unit);
        $product->category = $product->categoryOfThisCompany($category);
        $product->defaultTaxComponentIds = self::ids($defaultTaxComponentIds);

        return $product;
    }

    /**
     * @param list<Uuid> $defaultTaxComponentIds
     *
     * @return list<string> the fields that changed, none when the revision says what the product already says
     *
     * @throws InvalidProduct
     */
    public function revise(string $reference, ProductDetails $details, Unit $unit, ?ProductCategory $category, array $defaultTaxComponentIds, bool $isActive, \DateTimeImmutable $now): array
    {
        $reference = self::reference($reference);
        $unit = $this->unitOfThisCompany($unit);
        $category = $this->categoryOfThisCompany($category);
        $ids = self::ids($defaultTaxComponentIds);

        $changed = $reference === $this->reference ? [] : ['reference'];
        $changed = [...$changed, ...$details->differencesFrom($this->getDetails())];
        if (!$unit->getId()->equals($this->unit->getId())) {
            $changed[] = 'unitId';
        }
        if ($category?->getId()->toRfc4122() !== $this->category?->getId()->toRfc4122()) {
            $changed[] = 'categoryId';
        }
        if ($ids !== $this->defaultTaxComponentIds) {
            $changed[] = 'defaultTaxComponentIds';
        }
        if ($isActive !== $this->isActive) {
            $changed[] = 'isActive';
        }
        if ([] === $changed) {
            return [];
        }

        $priceBefore = $this->unitPriceNet;
        $this->reference = $reference;
        $this->apply($details);
        $this->settlePriceReview($priceBefore);
        $this->unit = $unit;
        $this->category = $category;
        $this->defaultTaxComponentIds = $ids;
        $this->isActive = $isActive;
        $this->updatedAt = $now;

        return $changed;
    }

    /**
     * The tracking a product of this kind may have: a service holds no stock, so it tracks nothing.
     *
     * @throws InvalidProduct
     */
    public static function trackingFor(ProductTracking $tracking, ProductKind $kind): ProductTracking
    {
        if (ProductTracking::None !== $tracking && ProductKind::Service === $kind) {
            throw new InvalidProduct('tracking', 'A service holds no stock, so it is tracked neither by lot nor by serial.', 'service_untracked');
        }

        return $tracking;
    }

    /**
     * Sets how its stock is told apart. Whether stock already moved is the use case's to know; this holds the rest.
     *
     * @return bool whether it changed
     *
     * @throws InvalidProduct
     */
    public function track(ProductTracking $tracking, \DateTimeImmutable $now): bool
    {
        self::trackingFor($tracking, $this->kind);
        if ($tracking === $this->tracking) {
            return false;
        }
        $this->tracking = $tracking;
        $this->updatedAt = $now;

        return true;
    }

    public function getTracking(): ProductTracking
    {
        return $this->tracking;
    }

    /**
     * @param array<string, string|int|float|bool> $values
     *
     * @return list<string> the fields that changed, named `customFields.<key>`
     */
    public function reviseCustomFields(array $values, \DateTimeImmutable $now): array
    {
        $changed = [];
        foreach (array_unique([...array_keys($this->customFields), ...array_keys($values)]) as $key) {
            if (($this->customFields[$key] ?? null) !== ($values[$key] ?? null)) {
                $changed[] = 'customFields.'.$key;
            }
        }
        if ([] !== $changed) {
            $this->customFields = $values;
            $this->updatedAt = $now;
        }

        return $changed;
    }

    /**
     * The codes the product answers to become exactly these (docs/SPEC.md § 7, 2026-09-22 11:05). A row whose code
     * stays is revised IN PLACE, never removed and added again: Doctrine inserts before it deletes, so the company's
     * unique key on the code would refuse the new row before the old one left. That a code is not held by ANOTHER
     * product is the use case's to check, since only it sees the company's other products.
     *
     * @param list<BarcodeLine> $lines
     *
     * @return bool whether anything changed
     *
     * @throws InvalidProduct naming the row at fault, `barcodes.<index>.<field>`
     */
    public function replaceBarcodes(array $lines, \DateTimeImmutable $now): bool
    {
        $wanted = [];
        foreach ($lines as $index => $line) {
            if (isset($wanted[$line->barcode->key])) {
                throw new InvalidProduct("barcodes.$index.code", \sprintf('The code %s is already on this product.', $line->barcode->code), 'barcode_twice');
            }
            if (null !== $line->supplier && !$line->supplier->getCompany()->getId()->equals($this->company->getId())) {
                throw new InvalidProduct("barcodes.$index.supplierId", 'A product\'s supplier code names a supplier of its own company.', 'unknown_choice');
            }
            $wanted[$line->barcode->key] = $line;
        }

        $changed = false;
        foreach ($this->barcodes as $row) {
            if (!isset($wanted[$row->getMatchKey()])) {
                $this->barcodes->removeElement($row);
                $changed = true;
            }
        }
        foreach ($wanted as $key => $line) {
            $row = $this->barcodes->findFirst(static fn (int $_, ProductBarcode $held): bool => $held->getMatchKey() === (string) $key);
            if (null === $row) {
                $this->barcodes->add(new ProductBarcode($this, $line, $now));
                $changed = true;
            } elseif ($row->write($line)) {
                $changed = true;
            }
            // A supplier's code says the product is bought from that vendor: the link is kept with it, and stays after it.
            if (null !== $line->supplier && $this->link($line->supplier, $now)) {
                $changed = true;
            }
        }
        if ($changed) {
            $this->updatedAt = $now;
        }

        return $changed;
    }

    /**
     * The vendors it is bought from become exactly these. A vendor a supplier's code still names stays: the code goes
     * first, or the order to that vendor would print a code of a vendor the product no longer has.
     *
     * @param list<Vendor> $vendors
     *
     * @return bool whether anything changed
     *
     * @throws InvalidProduct
     */
    public function replaceVendors(array $vendors, \DateTimeImmutable $now): bool
    {
        $wanted = [];
        foreach ($vendors as $index => $vendor) {
            if (!$vendor->getCompany()->getId()->equals($this->company->getId())) {
                throw new InvalidProduct("vendorIds.$index", 'A product\'s vendor is a vendor of its own company.', 'unknown_choice');
            }
            $wanted[$vendor->getId()->toRfc4122()] = $vendor;
        }
        foreach ($this->barcodes as $code) {
            $named = $code->getSupplier();
            if (null !== $named && !isset($wanted[$named->getId()->toRfc4122()])) {
                // The code itself is left unsaid: who may name vendors is not always who may read their codes.
                throw new InvalidProduct('vendorIds', \sprintf('Vendor %s still has a code for this product: remove the code first.', $named->getNumber()), 'vendor_has_code', ['number' => $named->getNumber()]);
            }
        }

        $changed = false;
        foreach ($this->vendors as $row) {
            if (!isset($wanted[$row->getVendor()->getId()->toRfc4122()])) {
                $this->vendors->removeElement($row);
                $changed = true;
            }
        }
        foreach ($wanted as $vendor) {
            $changed = $this->link($vendor, $now) || $changed;
        }
        if ($changed) {
            $this->updatedAt = $now;
        }

        return $changed;
    }

    /** @return list<Vendor> by number */
    public function getVendors(): array
    {
        $vendors = \array_map(static fn (ProductVendor $row): Vendor => $row->getVendor(), $this->vendors->getValues());
        usort($vendors, static fn (Vendor $a, Vendor $b): int => $a->getNumber() <=> $b->getNumber());

        return $vendors;
    }

    /** The row that says the product is bought from this vendor, if it is. */
    public function vendorLinkOf(Uuid $vendorId): ?ProductVendor
    {
        return $this->vendors->findFirst(static fn (int $_, ProductVendor $row): bool => $row->getVendor()->getId()->equals($vendorId));
    }

    private function link(Vendor $vendor, \DateTimeImmutable $now): bool
    {
        $id = $vendor->getId();
        if ($this->vendors->exists(static fn (int $_, ProductVendor $row): bool => $row->getVendor()->getId()->equals($id))) {
            return false;
        }
        $this->vendors->add(new ProductVendor($this, $vendor, $now));

        return true;
    }

    /** @return list<ProductBarcode> by role — unit, pack, supplier, internal — then by code */
    public function getBarcodes(): array
    {
        $rows = $this->barcodes->getValues();
        usort($rows, static fn (ProductBarcode $a, ProductBarcode $b): int => [$a->getRole()->rank(), $a->getCode()] <=> [$b->getRole()->rank(), $b->getCode()]);

        return $rows;
    }

    public function getDetails(): ProductDetails
    {
        return new ProductDetails($this->name, $this->description, $this->kind, $this->unitPriceNet, $this->costPrice, $this->substitutionGroup);
    }

    /**
     * Sets what the product costs the company, and nothing else about it.
     *
     * @return bool whether the cost changed: the same figure said with other decimals is no change
     */
    public function reviseCost(?string $cost, \DateTimeImmutable $now): bool
    {
        $details = $this->getDetails()->withCostPrice($cost);
        if ([] === $details->differencesFrom($this->getDetails())) {
            return false;
        }
        $this->apply($details);
        $this->settlePriceReview($this->unitPriceNet);
        $this->updatedAt = $now;

        return true;
    }

    /**
     * The cost moved under a price that was kept: the product holds the cost the price was set against until someone
     * adjusts the price or keeps it. A review already open keeps its first cost, so the whole drift is shown; a first
     * cost, a price of nothing or a cost that was nothing moves no margin. A cost falling to nothing, goods given for
     * free, holds the cost before it and shows nothing until a real cost comes.
     *
     * @return bool whether a review was opened
     */
    public function openPriceReview(?string $previousCost, \DateTimeImmutable $now): bool
    {
        if (null !== $this->priceReviewCost || null === $previousCost || null === $this->costPrice) {
            return false;
        }
        if (Decimal::of($previousCost)->compare(0) <= 0 || Decimal::of($this->unitPriceNet)->compare(0) <= 0
            || 0 === Decimal::of($previousCost)->compare(Decimal::of($this->costPrice))) {
            return false;
        }
        $this->priceReviewCost = Decimal::format(Decimal::of($previousCost), 4);
        $this->updatedAt = $now;

        return true;
    }

    /** None while the cost is nothing: a margin kept over it would give the goods away. */
    public function priceReview(): ?PriceReview
    {
        if (null === $this->priceReviewCost || null === $this->costPrice || 0 === Decimal::of($this->costPrice)->compare(0)) {
            return null;
        }

        return new PriceReview($this->priceReviewCost, $this->costPrice, $this->unitPriceNet);
    }

    /**
     * Sets the price that keeps the margin the product had, its rate or its amount as `$kept` says, rounded to `$scale`,
     * and closes the review.
     *
     * @return string the price set, at `$scale`
     */
    public function adjustPriceToReview(int $scale, \DateTimeImmutable $now, MarginKept $kept = MarginKept::Rate): string
    {
        $review = $this->priceReview() ?? throw new \LogicException('No price waits for a review on this product.');
        $price = $review->suggestedPrice($scale, $kept);
        $this->setAnother($price);
        $this->priceReviewCost = null;
        $this->updatedAt = $now;

        return $price;
    }

    /** Another price than the one a file could not reach leaves nothing of that to check. */
    private function setAnother(string $price): void
    {
        if (0 !== Decimal::of($price)->compare(Decimal::of($this->unitPriceNet))) {
            $this->priceNotReached = false;
        }
        $this->apply($this->getDetails()->withUnitPriceNet($price));
    }

    /**
     * Moves the price with its cost, as the company's setting asks, and keeps the price it had for « Annuler ».
     *
     * @return string the price set, at `$scale`
     */
    public function followCostWithPrice(int $scale, \DateTimeImmutable $now, MarginKept $kept = MarginKept::Rate): string
    {
        $before = $this->unitPriceNet;
        $cost = $this->priceReviewCost;
        $notReached = $this->priceNotReached;
        $price = $this->adjustPriceToReview($scale, $now, $kept);
        $this->priceFollowedFrom = Decimal::format(Decimal::of($before), 4);
        $this->priceFollowedCost = $cost;
        $this->priceFollowedNotReached = $notReached;

        return $price;
    }

    public function mayRestoreFollowedPrice(): bool
    {
        return null !== $this->priceFollowedFrom;
    }

    /**
     * Puts back the price a cost moved away when the price followed it, under the cost the move left, and closes any
     * review: the price kept, as « Garder le prix » would. Where the company asks it (`$reopenReview`), the review
     * opens again against the cost that price was set against, unless the cost has come back to it.
     *
     * @return string the price put back
     */
    public function restoreFollowedPrice(\DateTimeImmutable $now, bool $reopenReview = false): string
    {
        $price = $this->priceFollowedFrom ?? throw new \LogicException('No price followed its cost on this product since it was last set.');
        $cost = $this->priceFollowedCost;
        $this->priceNotReached = $this->priceFollowedNotReached;
        $this->apply($this->getDetails()->withUnitPriceNet($price));
        $this->priceReviewCost = null;
        if ($reopenReview && null !== $cost && null !== $this->costPrice && 0 !== Decimal::of($this->costPrice)->compare(Decimal::of($cost))) {
            $this->priceReviewCost = $cost;
        }
        $this->updatedAt = $now;

        return $price;
    }

    /** Keeps the price as it is under the new cost, and closes the review. */
    public function closePriceReview(\DateTimeImmutable $now): bool
    {
        if (null === $this->priceReviewCost) {
            return false;
        }
        $this->priceReviewCost = null;
        $this->updatedAt = $now;

        return true;
    }

    /**
     * What the product lacks, of what the scope may say, in the order a screen lists it. The list filter and « À
     * surveiller » read the same rules in the database (`ProductCheckRules`), which `ProductCheckRulesTest` holds to these.
     *
     * @return list<ProductCheckReason>
     */
    public function checkReasons(ProductCheckScope $scope): array
    {
        $goods = ProductKind::Goods === $this->kind;

        return array_values(array_filter($scope->reasons(), fn (ProductCheckReason $reason): bool => ($goods || !$reason->onlyForGoods()) && match ($reason) {
            ProductCheckReason::PriceMissing => 0 === Decimal::of($this->unitPriceNet)->compare(0) && !$this->zeroPriceIntended,
            ProductCheckReason::VendorMissing => $this->vendors->isEmpty(),
            ProductCheckReason::VatMissing => [] === $this->defaultTaxComponentIds,
            ProductCheckReason::CostMissing => null === $this->costPrice,
            ProductCheckReason::BarcodeMissing => $this->barcodes->isEmpty(),
            ProductCheckReason::CategoryMissing => null === $this->category,
            ProductCheckReason::UnitToConfirm => $this->unitToConfirm,
            ProductCheckReason::ToCount => $this->toCount,
            ProductCheckReason::PriceNotReached => $this->priceNotReached,
        }));
    }

    /**
     * Sets the mark a person put on it and whether its price of nothing is meant; a price that is not nothing means
     * nothing of the kind, so that is not kept.
     *
     * @return list<string> the fields that changed
     *
     * @throws InvalidProduct
     */
    public function reviseCheck(CheckMark $mark, bool $zeroPriceIntended, \DateTimeImmutable $now): array
    {
        $refusal = CheckMark::noteRefusal($mark->note);
        if (null !== $refusal) {
            throw new InvalidProduct('checkNote', $refusal->message, $refusal->reason, $refusal->params);
        }
        $zeroPriceIntended = $zeroPriceIntended && 0 === Decimal::of($this->unitPriceNet)->compare(0);
        $changed = [];
        if ($mark->marked !== $this->toCheck) {
            $changed[] = 'toCheck';
        }
        if ($mark->note !== $this->checkNote) {
            $changed[] = 'checkNote';
        }
        if ($zeroPriceIntended !== $this->zeroPriceIntended) {
            $changed[] = 'zeroPriceIntended';
        }
        if ([] !== $changed) {
            $this->toCheck = $mark->marked;
            $this->checkNote = $mark->note;
            $this->zeroPriceIntended = $zeroPriceIntended;
            $this->updatedAt = $now;
        }

        return $changed;
    }

    public function getCheckMark(): CheckMark
    {
        return new CheckMark($this->toCheck, $this->checkNote);
    }

    public function isZeroPriceIntended(): bool
    {
        return $this->zeroPriceIntended;
    }

    /** Goods, which a shelf holds, rather than a service. */
    public function isGoods(): bool
    {
        return ProductKind::Goods === $this->kind;
    }

    public function awaitsCount(): bool
    {
        return $this->toCount;
    }

    /** A new product a file gave its company's default unit, as it named none. */
    public function awaitUnitConfirmation(): void
    {
        $this->unitToConfirm = true;
    }

    /** @return bool whether a unit was waiting to be named */
    public function confirmUnit(\DateTimeImmutable $now): bool
    {
        if (!$this->unitToConfirm) {
            return false;
        }
        $this->unitToConfirm = false;
        $this->updatedAt = $now;

        return true;
    }

    /**
     * Whether the price written is the one kept: a file's price taxes included that no net price reaches leaves the
     * product to check, a price written as it is kept lifts that.
     *
     * @return bool whether that changed
     */
    public function priceReached(bool $reached, \DateTimeImmutable $now): bool
    {
        if ($this->priceNotReached === !$reached) {
            return false;
        }
        $this->priceNotReached = !$reached;
        $this->updatedAt = $now;

        return true;
    }

    /** A new product a file created with none of its stock known. */
    public function awaitCount(): void
    {
        $this->toCount = true;
    }

    /** @return bool whether a count was awaited */
    public function counted(\DateTimeImmutable $now): bool
    {
        if (!$this->toCount) {
            return false;
        }
        $this->toCount = false;
        $this->updatedAt = $now;

        return true;
    }

    /**
     * Something a product form shows beside the product, and kept outside it, changed (where it lives): its version
     * moves, so a list read before that change is refused rather than written over it.
     */
    public function touched(\DateTimeImmutable $now): void
    {
        $this->updatedAt = $now;
    }

    /** A typed price answers the review, as does the cost coming back to what the price was set against, or going. */
    private function settlePriceReview(string $priceBefore): void
    {
        if (null === $this->priceReviewCost) {
            return;
        }
        if (null === $this->costPrice
            || 0 === Decimal::of($this->costPrice)->compare(Decimal::of($this->priceReviewCost))
            || 0 !== Decimal::of($this->unitPriceNet)->compare(Decimal::of($priceBefore))) {
            $this->priceReviewCost = null;
        }
    }

    private function apply(ProductDetails $details): void
    {
        $this->name = $details->name;
        $this->description = $details->description;
        $this->kind = $details->kind;
        // Unset only while the product is being created, with nothing followed yet.
        if (isset($this->unitPriceNet) && 0 !== Decimal::of($this->unitPriceNet)->compare(Decimal::of($details->unitPriceNet))) {
            $this->priceFollowedFrom = null;
            $this->priceFollowedCost = null;
            $this->priceFollowedNotReached = false;
        }
        $this->unitPriceNet = $details->unitPriceNet;
        if (0 !== Decimal::of($this->unitPriceNet)->compare(0)) {
            $this->zeroPriceIntended = false;
        }
        $this->costPrice = $details->costPrice;
        $this->substitutionGroup = $details->substitutionGroup;
    }

    private function unitOfThisCompany(Unit $unit): Unit
    {
        if (!$unit->getCompany()->getId()->equals($this->company->getId())) {
            throw new InvalidProduct('unitId', 'A product is sold in a unit of its own company.', 'unknown_choice');
        }

        return $unit;
    }

    private function categoryOfThisCompany(?ProductCategory $category): ?ProductCategory
    {
        if (null !== $category && !$category->getCompany()->getId()->equals($this->company->getId())) {
            throw new InvalidProduct('categoryId', 'A product belongs to a category of its own company.', 'unknown_choice');
        }

        return $category;
    }

    private static function reference(string $reference): string
    {
        $reference = TypedText::trimmed($reference);
        if (1 !== preg_match(self::REFERENCE, $reference)) {
            throw new InvalidProduct('reference', \sprintf('"%s" is not a product reference: 1 to 32 letters, digits, dots, dashes, slashes or underscores.', $reference), 'invalid_reference', ['max' => 32]);
        }

        return $reference;
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<string>
     */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(\array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids)));
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function getReference(): string
    {
        return $this->reference;
    }

    public function getUnit(): Unit
    {
        return $this->unit;
    }

    public function getCategory(): ?ProductCategory
    {
        return $this->category;
    }

    /** @return list<string> */
    public function getDefaultTaxComponentIds(): array
    {
        return $this->defaultTaxComponentIds;
    }

    /** @return array<string, string|int|float|bool> */
    public function getCustomFields(): array
    {
        return $this->customFields;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function getMergedInto(): ?self
    {
        return $this->mergedInto;
    }

    /** Merged into another: issued documents and movements still name it, nothing new does. */
    public function isMergedAway(): bool
    {
        return null !== $this->mergedInto;
    }

    /** Why a new document may not name it, switched off as it is: merged into another, or deactivated. */
    public function whySwitchedOff(): string
    {
        return null === $this->mergedInto
            ? \sprintf('The product %s is deactivated.', $this->reference)
            : \sprintf('The product %s was merged into %s: a new document names the product kept.', $this->reference, $this->mergedInto->reference);
    }

    /**
     * The same, as the reason and parameters a screen says it in.
     *
     * @return array{string, array<string, string>}
     */
    public function switchedOffReason(): array
    {
        return null === $this->mergedInto
            ? ['product_deactivated', ['reference' => $this->reference]]
            : ['product_merged_choose', ['reference' => $this->reference, 'kept' => $this->mergedInto->reference]];
    }

    /** The product this one stands for: the product kept when it was merged away, itself otherwise. */
    public function standingFor(): self
    {
        return $this->mergedInto ?? $this;
    }
}
