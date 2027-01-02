<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Application;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\CustomFields\Domain\Exception\InvalidCustomFieldValue;
use App\CustomFields\Domain\Model\CustomFieldDefinition;
use App\CustomFields\Domain\Repository\CustomFieldDefinitionRepository;
use App\CustomFields\Domain\Service\CustomFieldValues;
use App\CustomFields\Domain\ValueObject\CustomFieldEntity;
use App\Fiscal\Domain\Model\Unit;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Fiscal\Domain\ValueObject\TaxKind;
use App\Module\Products\Application\Stock\ProductStockHistory;
use App\Module\Products\Domain\Exception\InvalidProduct;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Model\ProductBarcode;
use App\Module\Products\Domain\Model\ProductCategory;
use App\Module\Products\Domain\Model\ProductCostChange;
use App\Module\Products\Domain\Model\ProductVendor;
use App\Module\Products\Domain\Repository\ProductCategoryRepository;
use App\Module\Products\Domain\Repository\ProductCostChangeRepository;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Module\Products\Domain\ValueObject\Barcode;
use App\Module\Products\Domain\ValueObject\BarcodeLine;
use App\Module\Products\Domain\ValueObject\BarcodeRole;
use App\Module\Products\Domain\ValueObject\CostChangeSource;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductSearch;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\Repository\VendorRepository;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\RecordChanged;
use App\Shared\Application\RecordVersions;
use App\Shared\Application\Transactions;
use App\Shared\Domain\Service\Tree;
use App\Shared\Domain\Service\TypedText;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Tenancy\Domain\Model\Company;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A company's products. A product is sold in one of the company's active units and filed in one of its categories;
 * its default taxes are the company's active taxes charged on a line (VAT and levies: a stamp or a withholding
 * belongs to the document). A unit or a tax retired since stays with the products that already have it. Custom
 * field values are checked against the company's fields for products. Audited with the names of the fields a
 * revision changed, never their values.
 */
final readonly class ManageProducts implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'product';
    public const string CREATED = 'product.created';
    public const string REVISED = 'product.revised';

    public function __construct(
        private ProductRepository $products,
        private ProductCategoryRepository $categories,
        private UnitRepository $units,
        private TaxComponentRepository $taxes,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private CustomFieldDefinitionRepository $customFields,
        private ProductStockHistory $stockHistory,
        private Transactions $transactions,
        private VendorRepository $vendors,
        private ReadSetting $settings,
        private ProductCostChangeRepository $costChanges,
        private ProductReferences $references,
        private RecordVersions $versions,
        private PriceOnCostMove $priceMove,
        /** How many cost changes a product's history shows, the latest first: the operator's. */
        private int $costHistoryShown,
    ) {
    }

    /** @return Page<Product> */
    public function search(Company $company, ProductSearch $search, PageRequest $page): Page
    {
        return $this->products->search($company->getId(), $this->withSubcategories($company, $search), $page);
    }

    /** A category picked stands for every category under it, at any depth (docs/SPEC.md § 7, row 197). */
    private function withSubcategories(Company $company, ProductSearch $search): ProductSearch
    {
        if ([] === $search->categories) {
            return $search;
        }
        $parents = [];
        foreach ($this->categories->ofCompany($company->getId()) as $category) {
            $parents[$category->getId()->toRfc4122()] = $category->getParent()?->getId()->toRfc4122();
        }

        return $search->withCategories(Tree::withDescendants($search->categories, $parents));
    }

    /** @return list<Product> */
    public function list(Company $company): array
    {
        return $this->products->ofCompany($company->getId());
    }

    /**
     * The other active products that replace this one.
     *
     * @return list<Product>
     *
     * @throws ProductNotFound
     */
    public function substitutesOf(Company $company, Uuid $id): array
    {
        return $this->products->substitutesOf($this->get($company, $id));
    }

    /** @return list<array{name: string, products: int}> */
    public function substitutionGroups(Company $company): array
    {
        return $this->products->substitutionGroups($company->getId());
    }

    /**
     * The latest changes of what a product costs the company, the newest first.
     *
     * @return list<ProductCostChange>
     *
     * @throws ProductNotFound
     */
    public function costHistoryOf(Company $company, Uuid $id): array
    {
        return $this->costChanges->ofProduct($this->get($company, $id)->getId(), $company->getId(), $this->costHistoryShown);
    }

    /** @throws ProductNotFound */
    public function get(Company $company, Uuid $id): Product
    {
        return $this->products->ofIdInCompany($id, $company->getId()) ?? throw new ProductNotFound();
    }

    /** @throws ProductMergedAway */
    private static function notMergedAway(Product $product): void
    {
        if ($product->isMergedAway()) {
            throw new ProductMergedAway(\sprintf('The product %s was merged into %s: it is no longer revised.', $product->getReference(), $product->standingFor()->getReference()));
        }
    }

    /** The product as a write reads it: under a row lock, so another write of it waits rather than being refused. */
    private function locked(Company $company, Uuid $id): Product
    {
        return $this->products->lockedOfIdInCompany($id, $company->getId()) ?? throw new ProductNotFound();
    }

    /**
     * @throws ProductReferenceTaken
     * @throws ProductBarcodeTaken
     * @throws InvalidProduct
     */
    public function create(Company $company, ProductInput $input, ?Uuid $actorUserId): Product
    {
        return $this->transactions->run(function () use ($company, $input, $actorUserId): Product {
            $reference = TypedText::trimmed($input->reference);
            if ('' !== $reference && null !== $this->products->ofReferenceInCompany($reference, $company->getId())) {
                throw new ProductReferenceTaken();
            }
            $details = $input->seesCosts ? $input->details : $input->details->withCostPrice(null);
            $rows = $input->barcodes ?? [];
            $lines = $this->barcodeLines($company, $input->seesCosts ? $rows : $this->unseenCodesKept($rows, null), null);
            [$unit, $category] = $this->checked($company, $input, null);
            $tracking = Product::trackingFor($input->tracking ?? $this->defaultTracking($company, $category, $input->details->kind), $input->details->kind);
            $values = $this->customFieldValues($company, $input, null);
            // Left empty, it is given the next free one; a refusal from here on rolls the counter back with the product.
            if ('' === $reference) {
                $reference = $this->references->take($company, $category);
            }
            $now = $this->clock->now();
            $product = Product::create($company, $reference, $details, $unit, $category, $input->defaultTaxComponentIds, $now);
            $product->track($tracking, $now);
            $product->reviseCustomFields($values, $now);
            $product->replaceBarcodes($lines, $now);
            $vendors = $this->vendorsNamed($company, $input->vendorIds);
            if (null !== $vendors) {
                $product->replaceVendors($vendors, $now);
            }
            if (!$input->isActive) {
                $product->revise($reference, $details, $unit, $category, $input->defaultTaxComponentIds, false, $now);
            }
            if (null !== $input->check) {
                $product->reviseCheck($input->check->mark, $input->check->zeroPriceIntended, $now);
            }
            if (!$input->unitNamed) {
                $product->awaitUnitConfirmation();
            }
            if ($input->awaitsCount) {
                $product->awaitCount();
            }
            if (false === $input->priceReached) {
                $product->priceReached(false, $now);
            }
            $this->products->save($product);
            $this->record($company, $product->getId(), self::CREATED, [], $actorUserId);
            $this->keepCostChange($product, null, CostChangeSource::Created, $actorUserId, $now);

            return $product;
        });
    }

    /**
     * `$version` is the one the editor opened; an import, which revises what it finds, names none.
     *
     * @throws ProductNotFound
     * @throws ProductReferenceTaken
     * @throws ProductBarcodeTaken
     * @throws InvalidProduct
     * @throws RecordChanged
     * @throws ProductMergedAway
     */
    public function revise(Company $company, Uuid $id, ProductInput $input, ?Uuid $actorUserId, ?int $version = null, CostChangeSource $costSource = CostChangeSource::Edited, PriceUnderCost $price = PriceUnderCost::AsAsked): Product
    {
        return $this->transactions->run(function () use ($company, $id, $input, $actorUserId, $version, $costSource, $price): Product {
            $product = $this->locked($company, $id);
            if (null !== $version) {
                $this->versions->expect($product, $version);
            }
            self::notMergedAway($product);
            $holder = $this->products->ofReferenceInCompany(TypedText::trimmed($input->reference), $company->getId());
            if (null !== $holder && !$holder->getId()->equals($product->getId())) {
                throw new ProductReferenceTaken();
            }
            $details = $input->seesCosts ? $input->details : $input->details->withCostPrice($product->getDetails()->costPrice);
            $rows = null === $input->barcodes || $input->seesCosts ? $input->barcodes : $this->unseenCodesKept($input->barcodes, $product);
            $lines = null === $rows ? null : $this->barcodeLines($company, $rows, $product);
            [$unit, $category] = $this->checked($company, $input, $product);
            $this->assertStockKeepsItsMeaning($company, $product, $unit, $input->details->kind);
            $tracking = $this->trackingKeptByStock($company, $product, Product::trackingFor($input->tracking ?? $product->getTracking(), $input->details->kind));
            $values = $this->customFieldValues($company, $input, $product);
            $vendors = $this->vendorsNamed($company, $input->vendorIds);

            $now = $this->clock->now();
            $costBefore = $product->getDetails()->costPrice;
            $changed = $product->revise($input->reference, $details, $unit, $category, $input->defaultTaxComponentIds, $input->isActive, $now);
            if ($product->track($tracking, $now)) {
                $changed[] = 'tracking';
            }
            $changed = [...$changed, ...$product->reviseCustomFields($values, $now)];
            if (null !== $lines && $product->replaceBarcodes($lines, $now)) {
                $changed[] = 'barcodes';
            }
            // After the codes, which link their own vendors: a vendor a code still names stays linked.
            if (null !== $vendors && $product->replaceVendors($vendors, $now)) {
                $changed[] = 'vendors';
            }
            // After the price, which decides whether a price of nothing may be meant.
            if (null !== $input->check) {
                $changed = [...$changed, ...$product->reviseCheck($input->check->mark, $input->check->zeroPriceIntended, $now)];
            }
            if ($input->unitNamed && $product->confirmUnit($now)) {
                $changed[] = 'unitToConfirm';
            }
            if (null !== $input->priceReached && $product->priceReached($input->priceReached, $now)) {
                $changed[] = 'priceNotReached';
            }
            // A cost read in from a file naming no price is a cost moving under a kept price, as a receipt's is; a price
            // named beside it is its author's choice, the one already in force included, and a cost typed here is seen
            // beside its price. A file taken back is no cost moving: the one it had is back under the price it was set against.
            if (CostChangeSource::Import === $costSource && PriceUnderCost::PutBack !== $price && \in_array('costPrice', $changed, true) && null === $input->priceReached) {
                $changed = array_values(array_unique([...$changed, ...$this->priceMove->after($company, $product, $costBefore, $now, PriceUnderCost::Kept === $price)]));
            }
            if ([] !== $changed) {
                $this->products->save($product);
                $this->record($company, $product->getId(), self::REVISED, ['fields' => $changed], $actorUserId);
                if (\in_array('costPrice', $changed, true)) {
                    $this->keepCostChange($product, $costBefore, $costSource, $actorUserId, $now);
                }
            }

            return $product;
        });
    }

    /**
     * The codes a product answers to become exactly these (docs/SPEC.md § 7, 2026-09-22 11:05), written on their own
     * like the product's other tabs, and audited as a revision of the product's `barcodes`. A change moves the product's
     * version; given the version the list was read at, a product changed since is refused and nothing is written.
     *
     * @param list<BarcodeInput> $rows
     *
     * @throws ProductNotFound
     * @throws ProductBarcodeTaken
     * @throws InvalidProduct
     * @throws RecordChanged
     * @throws ProductMergedAway
     */
    public function replaceBarcodes(Company $company, Uuid $id, array $rows, ?Uuid $actorUserId, bool $seesCosts = true, ?int $version = null): Product
    {
        return $this->transactions->run(function () use ($company, $id, $rows, $actorUserId, $seesCosts, $version): Product {
            $product = $this->locked($company, $id);
            if (null !== $version) {
                $this->versions->expect($product, $version);
            }
            self::notMergedAway($product);
            $rows = $seesCosts ? $rows : $this->unseenCodesKept($rows, $product);
            if ($product->replaceBarcodes($this->barcodeLines($company, $rows, $product), $this->clock->now())) {
                $this->products->save($product);
                $this->record($company, $product->getId(), self::REVISED, ['fields' => ['barcodes']], $actorUserId);
            }

            return $product;
        });
    }

    /**
     * The product is bought from this vendor too, under the vendor's own code when one is given, as a file of who sells
     * what says it: the code is added beside the vendor's others, or moved to this vendor when the product holds it
     * under another; nothing is removed. Audited as a revision of the fields it changed, which it answers.
     *
     * @return list<string> the fields changed: `barcodes`, `vendors`, or none
     *
     * @throws ProductNotFound
     * @throws ProductBarcodeTaken
     * @throws InvalidProduct
     * @throws ProductMergedAway
     */
    public function addVendor(Company $company, Uuid $id, Uuid $vendorId, ?string $code, ?Uuid $actorUserId, bool $seesCosts = true): array
    {
        return $this->transactions->run(function () use ($company, $id, $vendorId, $code, $actorUserId, $seesCosts): array {
            $product = $this->locked($company, $id);
            self::notMergedAway($product);
            // A vendor's own code is read and written with costs; the vendor's name, with the product.
            if (null !== $code && !$seesCosts) {
                throw new InvalidProduct('barcodes', 'A supplier\'s code is written by someone who may read costs.', 'supplier_code_needs_cost');
            }
            [$vendor] = $this->vendorsNamed($company, [$vendorId]);
            $now = $this->clock->now();
            $before = \array_map(static fn (Vendor $held): string => $held->getId()->toRfc4122(), $product->getVendors());
            $changed = [];
            if (null !== $code && $product->replaceBarcodes($this->barcodeLines($company, self::withSupplierCode($product, $vendorId, $code), $product), $now)) {
                $changed[] = 'barcodes';
            }
            $product->replaceVendors([...$product->getVendors(), $vendor], $now);
            if (!\in_array($vendorId->toRfc4122(), $before, true)) {
                $changed[] = 'vendors';
            }
            if ([] !== $changed) {
                $this->products->save($product);
                $this->record($company, $product->getId(), self::REVISED, ['fields' => $changed], $actorUserId);
            }

            return $changed;
        });
    }

    /**
     * « Annuler cet import » for a file of who sells what: the vendors' own codes the file wrote go, then the links it
     * added, but a link whose vendor still holds a code on the product, which the file did not write, stays and is said:
     * the product is still bought from them under it. Audited as a revision of the fields it changed. A product merged
     * into another since keeps what it holds: its codes and vendors are the merge's to account for.
     *
     * @param list<Uuid> $linkIds    the product's links to vendors the file added
     * @param list<Uuid> $barcodeIds the product's vendors' codes the file wrote
     *
     * @return list<array{label: string, reason: string}> the links kept
     *
     * @throws ProductNotFound
     * @throws InvalidProduct
     */
    public function takeBackImported(Company $company, Uuid $id, array $linkIds, array $barcodeIds, ?Uuid $actorUserId): array
    {
        return $this->transactions->run(function () use ($company, $id, $linkIds, $barcodeIds, $actorUserId): array {
            $product = $this->locked($company, $id);
            $wanted = \array_map(static fn (Uuid $link): string => $link->toRfc4122(), $linkIds);
            $links = [];
            foreach ($product->getVendors() as $vendor) {
                $link = $product->vendorLinkOf($vendor->getId());
                if (null !== $link && \in_array($link->getId()->toRfc4122(), $wanted, true)) {
                    $links[] = $link;
                }
            }
            if ($product->isMergedAway()) {
                return \array_map(static fn (ProductVendor $link): array => ['label' => $product->getReference().' '.$link->getVendor()->getNumber(), 'reason' => 'product_merged'], $links);
            }
            $now = $this->clock->now();
            $taken = \array_map(static fn (Uuid $barcode): string => $barcode->toRfc4122(), $barcodeIds);
            $rows = [];
            foreach ($product->getBarcodes() as $held) {
                if (!\in_array($held->getId()->toRfc4122(), $taken, true)) {
                    $rows[] = new BarcodeInput($held->getRole()->value, $held->getCode(), $held->getQuantity(), $held->getSupplier()?->getId());
                }
            }
            $changed = [];
            if ($product->replaceBarcodes($this->barcodeLines($company, $rows, $product), $now)) {
                $changed[] = 'barcodes';
            }
            $kept = [];
            $going = [];
            foreach ($links as $link) {
                $vendorId = $link->getVendor()->getId();
                if (array_any($product->getBarcodes(), static fn (ProductBarcode $held): bool => $vendorId->equals($held->getSupplier()?->getId()))) {
                    $kept[] = ['label' => $product->getReference().' '.$link->getVendor()->getNumber(), 'reason' => 'vendor_has_code'];
                    continue;
                }
                $going[] = $vendorId->toRfc4122();
            }
            if ([] !== $going && $product->replaceVendors(array_values(array_filter($product->getVendors(), static fn (Vendor $vendor): bool => !\in_array($vendor->getId()->toRfc4122(), $going, true))), $now)) {
                $changed[] = 'vendors';
            }
            if ([] !== $changed) {
                $this->products->save($product);
                $this->record($company, $product->getId(), self::REVISED, ['fields' => $changed], $actorUserId);
            }

            return $kept;
        });
    }

    /**
     * A file replacing who a product is bought from drops the vendors it no longer names: each goes with the codes it
     * holds on the product, which only somebody who may read costs writes (the caller has checked it). Audited as a
     * revision of the fields it changed.
     *
     * @param list<Uuid> $vendorIds
     *
     * @return list<array{link: Uuid, vendor: Uuid, number: string, codes: list<array{role: string, code: string, quantity: int}>}>
     *                                                                                                                              what went, by vendor number
     *
     * @throws ProductNotFound
     * @throws ProductMergedAway
     */
    public function dropVendors(Company $company, Uuid $id, array $vendorIds, ?Uuid $actorUserId): array
    {
        return $this->transactions->run(function () use ($company, $id, $vendorIds, $actorUserId): array {
            $product = $this->locked($company, $id);
            self::notMergedAway($product);
            $going = \array_map(static fn (Uuid $vendor): string => $vendor->toRfc4122(), $vendorIds);
            $dropped = [];
            foreach ($product->getVendors() as $vendor) {
                $link = $product->vendorLinkOf($vendor->getId());
                if (null === $link || !\in_array($vendor->getId()->toRfc4122(), $going, true)) {
                    continue;
                }
                $codes = [];
                foreach ($product->getBarcodes() as $held) {
                    if ($vendor->getId()->equals($held->getSupplier()?->getId())) {
                        $codes[] = ['role' => $held->getRole()->value, 'code' => $held->getCode(), 'quantity' => $held->getQuantity()];
                    }
                }
                $dropped[] = ['link' => $link->getId(), 'vendor' => $vendor->getId(), 'number' => $vendor->getNumber(), 'codes' => $codes];
            }
            if ([] === $dropped) {
                return [];
            }
            $now = $this->clock->now();
            $rows = [];
            foreach ($product->getBarcodes() as $held) {
                $supplier = $held->getSupplier()?->getId()->toRfc4122();
                if (null === $supplier || !\in_array($supplier, $going, true)) {
                    $rows[] = new BarcodeInput($held->getRole()->value, $held->getCode(), $held->getQuantity(), $held->getSupplier()?->getId());
                }
            }
            $changed = [];
            if ($product->replaceBarcodes($this->barcodeLines($company, $rows, $product), $now)) {
                $changed[] = 'barcodes';
            }
            if ($product->replaceVendors(array_values(array_filter($product->getVendors(), static fn (Vendor $vendor): bool => !\in_array($vendor->getId()->toRfc4122(), $going, true))), $now)) {
                $changed[] = 'vendors';
            }
            $this->products->save($product);
            $this->record($company, $product->getId(), self::REVISED, ['fields' => $changed], $actorUserId);
            usort($dropped, static fn (array $a, array $b): int => $a['number'] <=> $b['number']);

            return $dropped;
        });
    }

    /**
     * « Annuler cet import » for a file that replaced who a product is bought from: a vendor it dropped is linked again
     * with the codes it held. What cannot come back stays where it is and is said: a code another product holds since,
     * a vendor gone or merged into another since, a product gone or merged since. Audited as a revision.
     *
     * @param list<array{role: string, code: string, quantity: int}> $codes
     *
     * @return list<array{label: string, reason: string}> what was not put back
     */
    public function putBackVendor(Company $company, Uuid $id, Uuid $vendorId, string $number, array $codes, ?Uuid $actorUserId): array
    {
        return $this->transactions->run(function () use ($company, $id, $vendorId, $number, $codes, $actorUserId): array {
            // Read rather than locked(), which throws: a throw here would roll the whole undo back.
            $product = $this->products->ofIdInCompany($id, $company->getId());
            if (null === $product) {
                return [['label' => $number, 'reason' => 'product_gone']];
            }
            $label = $product->getReference().' '.$number;
            if ($product->isMergedAway()) {
                return [['label' => $label, 'reason' => 'product_merged']];
            }
            $vendor = $this->vendors->ofIdInCompany($vendorId, $company->getId());
            if (null === $vendor) {
                return [['label' => $label, 'reason' => 'vendor_gone']];
            }
            if ($vendor->isMergedAway()) {
                return [['label' => $label, 'reason' => 'vendor_merged']];
            }
            $product = $this->locked($company, $id);
            $now = $this->clock->now();
            $kept = [];
            $rows = \array_map(static fn (ProductBarcode $held): BarcodeInput => new BarcodeInput($held->getRole()->value, $held->getCode(), $held->getQuantity(), $held->getSupplier()?->getId()), $product->getBarcodes());
            foreach ($codes as $code) {
                $held = $this->products->barcodeOfKeyInCompany(Barcode::keyOf($code['code']), $company->getId());
                if (null !== $held) {
                    if (!$held->getProduct()->getId()->equals($product->getId())) {
                        $kept[] = ['label' => $label.' '.$code['code'], 'reason' => 'barcode_taken'];
                    }
                    continue;
                }
                $rows[] = new BarcodeInput($code['role'], $code['code'], $code['quantity'], $vendorId);
            }
            $changed = [];
            if ($product->replaceVendors([...$product->getVendors(), $vendor], $now)) {
                $changed[] = 'vendors';
            }
            if ($product->replaceBarcodes($this->barcodeLines($company, $rows, $product), $now)) {
                $changed[] = 'barcodes';
            }
            if ([] !== $changed) {
                $this->products->save($product);
                $this->record($company, $product->getId(), self::REVISED, ['fields' => $changed], $actorUserId);
            }

            return $kept;
        });
    }

    /**
     * « Annuler cet import » for a code a file moved from one of a product's vendors to another: it is the first's
     * again, who the product is bought from again. One changed since stays as it was set and is said, as is one whose
     * vendor or product is gone or merged since; one given back by hand already needs nothing. Audited as a revision.
     *
     * @return list<array{label: string, reason: string}> what was not given back
     */
    public function giveBackVendorCode(Company $company, Uuid $id, string $code, Uuid $from, string $number, Uuid $to, ?Uuid $actorUserId): array
    {
        return $this->transactions->run(function () use ($company, $id, $code, $from, $number, $to, $actorUserId): array {
            // Read rather than locked(), which throws: a throw here would roll the whole undo back.
            $product = $this->products->ofIdInCompany($id, $company->getId());
            if (null === $product) {
                return [['label' => $number.' '.$code, 'reason' => 'product_gone']];
            }
            $label = $product->getReference().' '.$number.' '.$code;
            if ($product->isMergedAway()) {
                return [['label' => $label, 'reason' => 'product_merged']];
            }
            $product = $this->locked($company, $id);
            $held = array_find($product->getBarcodes(), static fn (ProductBarcode $each): bool => BarcodeRole::Supplier === $each->getRole() && Barcode::keyOf($code) === $each->getMatchKey());
            $holder = $held?->getSupplier()?->getId();
            if (null !== $holder && $holder->equals($from)) {
                return [];
            }
            if (null === $holder || !$holder->equals($to)) {
                return [['label' => $label, 'reason' => 'code_changed']];
            }
            $vendor = $this->vendors->ofIdInCompany($from, $company->getId());
            if (null === $vendor || $vendor->isMergedAway()) {
                return [['label' => $label, 'reason' => null === $vendor ? 'vendor_gone' : 'vendor_merged']];
            }
            $now = $this->clock->now();
            $changed = $product->replaceVendors([...$product->getVendors(), $vendor], $now) ? ['vendors'] : [];
            if ($product->replaceBarcodes($this->barcodeLines($company, self::withSupplierCode($product, $from, $code), $product), $now)) {
                $changed[] = 'barcodes';
            }
            $this->products->save($product);
            $this->record($company, $product->getId(), self::REVISED, ['fields' => $changed], $actorUserId);

            return [];
        });
    }

    /**
     * The product's codes with `$code` as this vendor's: the one held under that code becomes the vendor's, else the
     * code is added.
     *
     * @return list<BarcodeInput>
     */
    private static function withSupplierCode(Product $product, Uuid $vendorId, string $code): array
    {
        $key = Barcode::keyOf($code);
        $rows = [];
        $placed = false;
        foreach ($product->getBarcodes() as $held) {
            $mine = BarcodeRole::Supplier === $held->getRole() && $key === $held->getMatchKey();
            $placed = $placed || $mine;
            $rows[] = new BarcodeInput($held->getRole()->value, $held->getCode(), $held->getQuantity(), $mine ? $vendorId : $held->getSupplier()?->getId());
        }

        return $placed ? $rows : [...$rows, new BarcodeInput(BarcodeRole::Supplier->value, $code, 1, $vendorId)];
    }

    /**
     * The codes a writer who may not read costs sends, with the supplier's codes they were never shown kept as stored
     * (docs/SPEC.md § 7, 2026-09-23 09:45, slice 5): a list they cannot see whole would otherwise erase them.
     *
     * @param list<BarcodeInput> $rows
     *
     * @return list<BarcodeInput>
     *
     * @throws InvalidProduct when a row is a supplier's code, which only one who may read costs writes
     */
    private function unseenCodesKept(array $rows, ?Product $held): array
    {
        foreach ($rows as $index => $row) {
            if (BarcodeRole::Supplier->value === $row->role) {
                // The role is not offered to whoever may not read costs: only a page read before a permission changed sends it.
                throw new InvalidProduct("barcodes.$index.role", 'A supplier\'s code is written by someone who may read costs.', 'unknown_choice');
            }
        }
        foreach ($held?->getBarcodes() ?? [] as $code) {
            if (BarcodeRole::Supplier === $code->getRole()) {
                $rows[] = new BarcodeInput($code->getRole()->value, $code->getCode(), $code->getQuantity(), $code->getSupplier()?->getId());
            }
        }

        return $rows;
    }

    /**
     * The vendors named, found in the company; null when none are named, which keeps them.
     *
     * Who a product is bought from is read by whoever reads the product, so whoever writes it names them; only the
     * vendors' own codes stay with costs.
     *
     * @param list<Uuid>|null $ids
     *
     * @return ($ids is null ? null : list<Vendor>)
     *
     * @throws InvalidProduct
     */
    private function vendorsNamed(Company $company, ?array $ids): ?array
    {
        if (null === $ids) {
            return null;
        }
        $vendors = [];
        foreach ($ids as $index => $id) {
            $vendor = $this->vendors->ofIdInCompany($id, $company->getId())
                ?? throw new InvalidProduct("vendorIds.$index", 'No vendor of this company has this id.', 'unknown_choice');
            if ($vendor->isMergedAway()) {
                throw new InvalidProduct("vendorIds.$index", 'This vendor was merged into another: name that one.', 'unknown_choice');
            }
            $vendors[] = $vendor;
        }

        return $vendors;
    }

    /**
     * What the input names, found in the company and checked; what the product already has is kept even retired.
     *
     * @return array{Unit, ProductCategory|null}
     */
    private function checked(Company $company, ProductInput $input, ?Product $current): array
    {
        $unit = $this->units->ofIdInCompany($input->unitId, $company->getId())
            ?? throw new InvalidProduct('unitId', 'No unit of this company has this id.', 'unknown_choice');
        if (!$unit->isActive() && !(null !== $current && $current->getUnit()->getId()->equals($unit->getId()))) {
            throw new InvalidProduct('unitId', \sprintf('The unit %s is retired.', $unit->getCode()), 'unknown_choice');
        }

        $category = null;
        if (null !== $input->categoryId) {
            $category = $this->categories->ofIdInCompany($input->categoryId, $company->getId())
                ?? throw new InvalidProduct('categoryId', 'No product category of this company has this id.', 'unknown_choice');
        }

        $kept = $current?->getDefaultTaxComponentIds() ?? [];
        foreach ($input->defaultTaxComponentIds as $taxId) {
            $tax = $this->taxes->ofIdInCompany($taxId, $company->getId())
                ?? throw new InvalidProduct('defaultTaxComponentIds', \sprintf('No tax of this company has the id %s.', $taxId->toRfc4122()), 'unknown_tax');
            if (!$tax->isActive() && !\in_array($taxId->toRfc4122(), $kept, true)) {
                throw new InvalidProduct('defaultTaxComponentIds', \sprintf('The tax %s is retired.', $tax->getCode()), 'unknown_tax');
            }
            if (TaxKind::PercentageLine !== $tax->getKind()) {
                throw new InvalidProduct('defaultTaxComponentIds', \sprintf('%s is charged on a document, not on a line.', $tax->getCode()), 'tax_on_document', ['tax' => $tax->getName()]);
            }
        }

        return [$unit, $category];
    }

    /**
     * Stock is the sum of a product's movements in its unit: once stock was moved, a new unit would silently rename every
     * figure (10 kg read as 10 g), and a service is never counted again. Becoming goods breaks nothing.
     *
     * @throws InvalidProduct
     */
    private function assertStockKeepsItsMeaning(Company $company, Product $product, Unit $unit, ProductKind $kind): void
    {
        $unitChanges = !$unit->getId()->equals($product->getUnit()->getId());
        $leavesGoods = ProductKind::Goods === $product->getDetails()->kind && ProductKind::Goods !== $kind;
        if ((!$unitChanges && !$leavesGoods) || !$this->stockHistory->hasMovements($product->getId(), $company->getId())) {
            return;
        }
        if ($unitChanges) {
            throw new InvalidProduct('unitId', \sprintf('Stock of %s was moved in %s, so it keeps that unit.', $product->getReference(), $product->getUnit()->getCode()), 'unit_kept_by_stock', ['unit' => $product->getUnit()->getCode()]);
        }

        throw new InvalidProduct('kind', \sprintf('Stock of %s was moved, so it stays goods.', $product->getReference()), 'kind_kept_by_stock');
    }

    /** What the company, else the category the product is filed in, says a product not saying is followed by. */
    private function defaultTracking(Company $company, ?ProductCategory $category, ProductKind $kind): ProductTracking
    {
        if (ProductKind::Goods !== $kind) {
            return ProductTracking::None;
        }
        $value = $this->settings->value(new SettingContext($company, productCategoryId: $category?->getId()), 'article.traceability');

        return \is_string($value) ? ProductTracking::tryFrom($value) ?? ProductTracking::None : ProductTracking::None;
    }

    /**
     * A movement written without a lot cannot be given one afterwards, nor a lot taken off one (docs/SPEC.md § 7,
     * 2026-09-23 02:40): once stock moved, the tracking is the one it moved under.
     *
     * @throws InvalidProduct
     */
    private function trackingKeptByStock(Company $company, Product $product, ProductTracking $tracking): ProductTracking
    {
        if ($tracking !== $product->getTracking() && $this->stockHistory->hasMovements($product->getId(), $company->getId())) {
            throw new InvalidProduct('tracking', \sprintf('Stock of %s was moved %s, so it stays that way.', $product->getReference(), ProductTracking::None === $product->getTracking() ? 'without lots' : 'by '.$product->getTracking()->value), 'tracking_kept_by_stock');
        }

        return $tracking;
    }

    /**
     * The codes the input names, each checked as a line and against the company (docs/SPEC.md § 7, 2026-09-22 11:05):
     * a code another product holds, in any role, is refused naming that product. The product's own codes are its to
     * keep. A refusal names the row, `barcodes.<index>.<field>`, so a form can put it under the right line.
     *
     * @param list<BarcodeInput> $rows
     *
     * @return list<BarcodeLine>
     *
     * @throws InvalidProduct
     * @throws ProductBarcodeTaken
     */
    private function barcodeLines(Company $company, array $rows, ?Product $revising): array
    {
        $lines = [];
        foreach ($rows as $index => $row) {
            $role = BarcodeRole::tryFrom($row->role)
                ?? throw new InvalidProduct("barcodes.$index.role", 'A code is a unit, pack, supplier or internal code.', 'not_one_of', ['choices' => implode(', ', array_column(BarcodeRole::cases(), 'value'))]);
            $supplier = null;
            if (null !== $row->supplierId) {
                $supplier = $this->vendors->ofIdInCompany($row->supplierId, $company->getId())
                    ?? throw new InvalidProduct("barcodes.$index.supplierId", 'No supplier of this company has this id.', 'unknown_choice');
                if ($supplier->isMergedAway()) {
                    throw new InvalidProduct("barcodes.$index.supplierId", 'This supplier was merged into another: name that one.', 'unknown_choice');
                }
            }
            try {
                $line = new BarcodeLine($role, new Barcode($row->code), $row->quantity, $supplier);
            } catch (InvalidProduct $refused) {
                throw new InvalidProduct("barcodes.$index.{$refused->field}", $refused->getMessage(), $refused->reason, $refused->params);
            }
            $held = $this->products->barcodeOfKeyInCompany($line->barcode->key, $company->getId());
            if (null !== $held && !(null !== $revising && $held->getProduct()->getId()->equals($revising->getId()))) {
                throw new ProductBarcodeTaken($held->getProduct()->getReference(), $line->barcode->code, $index);
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /** @return array<string, string|int|float|bool> */
    private function customFieldValues(Company $company, ProductInput $input, ?Product $current): array
    {
        $rules = \array_map(static fn (CustomFieldDefinition $field) => $field->rule(), $this->customFields->ofCompanyAndEntity($company->getId(), CustomFieldEntity::Product));
        try {
            return CustomFieldValues::checked($rules, $input->customFields, $current?->getCustomFields() ?? []);
        } catch (InvalidCustomFieldValue $refused) {
            throw new InvalidProduct($refused->field, $refused->getMessage(), $refused->reason, $refused->params);
        }
    }

    /** The cost a product now has, kept against the one it had; nothing when there is no cost to keep. */
    private function keepCostChange(Product $product, ?string $before, CostChangeSource $source, ?Uuid $actorUserId, \DateTimeImmutable $now): void
    {
        $after = $product->getDetails()->costPrice;
        if ((null === $before || is_numeric($before)) && (null === $after || is_numeric($after)) && $before !== $after) {
            $this->costChanges->save(new ProductCostChange($product, $before, $after, $source, null, $actorUserId, $now));
        }
    }

    /** @param array<string, mixed> $changes */
    private function record(Company $company, Uuid $productId, string $action, array $changes, ?Uuid $actorUserId): void
    {
        $this->audit->record(new AuditEntry(self::ENTITY_TYPE, $productId, $action, $actorUserId, $changes, $company->getId()));
    }

    public function auditActions(): array
    {
        return [
            self::CREATED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::REVISED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
