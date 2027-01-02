<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Import;

use App\ImportExport\Application\DeclaresImport;
use App\ImportExport\Application\ImportChoice;
use App\ImportExport\Application\ImportColumn;
use App\ImportExport\Application\ImportContext;
use App\ImportExport\Application\ImportMode;
use App\ImportExport\Application\ImportRecord;
use App\ImportExport\Application\ImportSubject;
use App\ImportExport\Application\ImportSwitch;
use App\ImportExport\Application\RowFaults;
use App\ImportExport\Application\RowIdentity;
use App\ImportExport\Application\RowImported;
use App\ImportExport\Application\RowNotes;
use App\ImportExport\Application\RowRejected;
use App\ImportExport\Application\UnknownImportSubject;
use App\Module\Products\Application\ManageProducts;
use App\Module\Products\Application\ProductBarcodeTaken;
use App\Module\Products\Application\ProductImportSettings;
use App\Module\Products\Domain\Exception\InvalidProduct;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Model\ProductBarcode;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Module\Products\Domain\ValueObject\Barcode;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Module\Products\Infrastructure\Module\ProductsModule;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Module\Vendors\Domain\Repository\VendorRepository;
use App\Module\Vendors\Infrastructure\Module\VendorsModule;
use App\ModuleRegistry\Application\ModuleStates;
use App\Shared\Infrastructure\Doctrine\LetGo;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Who each product is bought from, from a file: a row names a product by its reference and a vendor by its number,
 * with the vendor's own code for the product when there is one. A product bought from several vendors has a row for
 * each, and a vendor who gave it several codes a row for each code, as ProductVendorExport writes them. Written through
 * ManageProducts::addVendor, the product's own rules: a file adds links and codes, never removes one, as the product
 * file's supplier columns do, unless it is a whole list (« Remplacer », import.product_vendors_mode): then each product
 * it names keeps only the vendors it names for it, a vendor dropped going with its codes, which the product's first row
 * says, preview and run alike, and « Annuler cet import » puts back (PutBackDroppedVendors).
 *
 * Who a product is bought from is read with the product, so whoever writes products may import it while the company
 * keeps vendors; a vendor's own code is read with costs, so its column is offered only to somebody who may read them.
 */
final readonly class ProductVendorImport implements DeclaresImport
{
    public const string KEY = 'product-vendors';
    public const string MODE = 'mode';
    public const string MODE_ADD = 'add';
    public const string MODE_REPLACE = 'replace';
    /** The removals a replace keeps for its undo: one per vendor dropped from a product. */
    public const string DROPPED = 'product_vendor';
    /** The codes an update takes from one of a product's vendors for another, kept for its undo. */
    public const string MOVED = 'product_barcode';

    public function __construct(
        private ManageProducts $manage,
        private ProductRepository $products,
        private VendorRepository $vendors,
        private CompanyGuard $guard,
        private ModuleStates $modules,
        private EntityManagerInterface $entityManager,
        private LetGo $letGo,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function permission(): string
    {
        return ProductPermission::WRITE;
    }

    public function module(): string
    {
        return ProductsModule::KEY;
    }

    public function identityColumns(): array
    {
        return ['product_reference', 'vendor_number'];
    }

    public function updates(): bool
    {
        return true;
    }

    public function identityOf(Company $company, ImportRecord $record): ?RowIdentity
    {
        $pair = RowIdentity::ofColumns($record, $this->identityColumns());
        $code = $record->value('vendor_code');
        if (null === $pair || null === $code) {
            return $pair;
        }

        // A vendor's several codes are as many rows; the same code twice, read as a scan reads it, is one too many.
        return new RowIdentity($pair->column, $pair->key."\x1f".Barcode::keyOf($code), $pair->named.' and vendor_code');
    }

    public function subjectFor(Company $company): ImportSubject
    {
        if (!$this->modules->isEnabled($company->getId(), VendorsModule::KEY)) {
            throw new UnknownImportSubject(\sprintf('Nothing named "%s" can be imported.', self::KEY));
        }

        $costs = $this->guard->may($company, ProductPermission::COST_READ);

        return new ImportSubject(self::KEY, [
            new ImportColumn('product_reference', 'import.product_vendors.product_reference', true, 'VIS-6X40', 'import.product_vendors.product_reference_note', code: true),
            new ImportColumn('vendor_number', 'import.product_vendors.vendor_number', true, 'FRN-0001', 'import.product_vendors.vendor_number_note', code: true),
            ...$costs
                ? [new ImportColumn('vendor_code', 'import.product_vendors.vendor_code', false, 'SF-883', 'import.product_vendors.vendor_code_note', code: true)]
                : [],
        ], $costs ? [
            // A vendor dropped takes its codes, read with costs: the whole list is offered to whoever may read them.
            new ImportSwitch(self::MODE, 'import.product_vendors.mode', 'import.product_vendors.mode_note', [
                new ImportChoice(self::MODE_ADD, 'import.product_vendors.mode_add'),
                new ImportChoice(self::MODE_REPLACE, 'import.product_vendors.mode_replace'),
            ], ProductImportSettings::PRODUCT_VENDORS_MODE),
        ] : []);
    }

    public function import(Company $company, ImportRecord $record, ImportMode $mode, ?Uuid $actorUserId, RowNotes $notes, ImportContext $context): RowImported
    {
        // Every cell is read before anything is written, and every fault found is said at once.
        $faults = new RowFaults();
        $product = $faults->read(fn (): Product => $this->productOf($company, $record));
        $named = $faults->read(fn (): Vendor => $this->vendorOf($company, $record));
        $faults->stopIfAny();
        \assert(null !== $product && null !== $named);
        $vendor = MergedVendors::followed($named, 'vendor_number', $notes);
        $replace = self::MODE_REPLACE === $context->chosen(self::MODE);
        if ($replace && ImportMode::Create === $mode) {
            throw new RowRejected('vendor_number', 'A file replacing who each product is bought from names the vendors it keeps: import it in "create and update" mode.', 'replace_needs_upsert');
        }
        if ($replace) {
            $this->dropUnnamed($company, $product, $actorUserId, $notes, $context);
        }

        try {
            $linked = array_any($product->getVendors(), static fn (Vendor $held): bool => $held->getId()->equals($vendor->getId()));
            /** @var \ArrayObject<string, true> $linkedHere the pairs this file linked, whose further codes come on rows of their own */
            $linkedHere = $context->once('linked-here', static fn (): \ArrayObject => new \ArrayObject());
            $pair = $product->getId()->toRfc4122().$vendor->getId()->toRfc4122();
            $creating = ImportMode::Create === $mode;
            if ($linked && $creating && !isset($linkedHere[$pair])) {
                throw new RowRejected('vendor_number', 'This product is already bought from this vendor. Import in "create and update" mode to change it.', 'already_exists');
            }
            $linkedHere[$pair] = true;
            $seesCosts = $context->once('sees-costs', fn (): bool => $this->guard->may($company, ProductPermission::COST_READ));
            $code = $record->value('vendor_code');
            $codeHeld = null === $code ? null : array_find($product->getBarcodes(), static fn (ProductBarcode $held): bool => Barcode::keyOf($code) === $held->getMatchKey());
            $heldBy = $codeHeld?->getSupplier();
            $changed = $this->manage->addVendor($company, $product->getId(), $vendor->getId(), $code, $actorUserId, $seesCosts);
            // What the row made, for « Annuler cet import »: the link, and the vendor's code when the product held none like it, or who held the one it took.
            $written = $this->products->ofIdInCompany($product->getId(), $company->getId()) ?? $product;
            $link = $linked ? null : $written->vendorLinkOf($vendor->getId());
            if (null !== $link) {
                $context->created('product_vendor', $link->getId());
            }
            if (null !== $codeHeld && null !== $heldBy && !$heldBy->getId()->equals($vendor->getId())) {
                $context->removed(self::MOVED, $codeHeld->getId(), [
                    'product' => $product->getId()->toRfc4122(),
                    'code' => $codeHeld->getCode(),
                    'from' => $heldBy->getId()->toRfc4122(),
                    'number' => $heldBy->getNumber(),
                    'to' => $vendor->getId()->toRfc4122(),
                ]);
            }
            if (null !== $code && null === $codeHeld) {
                foreach ($written->getBarcodes() as $held) {
                    if (Barcode::keyOf($code) === $held->getMatchKey() && $vendor->getId()->equals($held->getSupplier()?->getId())) {
                        $context->created('product_barcode', $held->getId());
                    }
                }
            }

            return match (true) {
                !$linked, $creating && [] !== $changed => RowImported::Created,
                [] !== $changed => RowImported::Updated,
                default => RowImported::Unchanged,
            };
        } catch (ProductBarcodeTaken $taken) {
            throw new RowRejected('vendor_code', $taken->getMessage(), 'barcode_taken', ['reference' => $taken->heldBy]);
        } catch (InvalidProduct $refused) {
            throw new RowRejected(str_starts_with($refused->field, 'barcodes.') ? 'vendor_code' : 'vendor_number', $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params);
        } finally {
            // Doctrine's batch processing: a row's product leaves the unit of work once written, or a file costs the
            // square of its length; the next row reads it again through the repository.
            if ($this->entityManager->contains($product)) {
                $this->letGo->detach($product);
            }
        }
    }

    public function finished(Company $company, ImportContext $context, ?Uuid $actorUserId): void
    {
    }

    /**
     * At a product's first row in a whole list, the vendors no row of the file names for it go, with their codes; each
     * is said on that row and kept for the undo.
     */
    private function dropUnnamed(Company $company, Product $product, ?Uuid $actorUserId, RowNotes $notes, ImportContext $context): void
    {
        /** @var \ArrayObject<string, true> $done */
        $done = $context->once('replace-done', static fn (): \ArrayObject => new \ArrayObject());
        $key = $product->getId()->toRfc4122();
        if (isset($done[$key])) {
            return;
        }
        $done[$key] = true;
        $named = $context->once('replace-named', fn (): array => $this->namedByTheFile($company, $context->records));
        $going = array_values(array_filter(
            $product->getVendors(),
            static fn (Vendor $held): bool => !isset($named[$key][$held->getId()->toRfc4122()]),
        ));
        if ([] === $going) {
            return;
        }
        foreach ($this->manage->dropVendors($company, $product->getId(), \array_map(static fn (Vendor $held): Uuid => $held->getId(), $going), $actorUserId) as $dropped) {
            $notes->note('vendor_number', 'vendor_dropped', ['number' => $dropped['number'], 'codes' => \count($dropped['codes'])]);
            $context->removed(self::DROPPED, $dropped['link'], [
                'product' => $key,
                'vendor' => $dropped['vendor']->toRfc4122(),
                'number' => $dropped['number'],
                'codes' => $dropped['codes'],
            ]);
        }
        // The product was written past the unit of work this row read: the row reads it again.
        $this->entityManager->refresh($product);
    }

    /**
     * The vendors each product is named with in the file, as its rows will write them: a product merged away stands for
     * the one kept, a vendor merged away for its survivor. A row naming nothing known is refused on its own.
     *
     * @param list<ImportRecord> $records
     *
     * @return array<string, array<string, true>> vendor ids by product id
     */
    private function namedByTheFile(Company $company, array $records): array
    {
        $named = [];
        foreach ($records as $record) {
            $reference = $record->value('product_reference');
            $number = $record->value('vendor_number');
            $product = null === $reference ? null : $this->products->ofReferenceInCompany($reference, $company->getId());
            $vendor = null === $number ? null : $this->vendors->ofNumberInCompany($number, $company->getId());
            if (null !== $product && null !== $vendor) {
                $named[$product->standingFor()->getId()->toRfc4122()][$vendor->standingFor()->getId()->toRfc4122()] = true;
            }
        }

        return $named;
    }

    /** @throws RowRejected */
    private function productOf(Company $company, ImportRecord $record): Product
    {
        $reference = $record->value('product_reference')
            ?? throw new RowRejected('product_reference', 'Every row names a product by its reference.', 'value_required');

        $product = $this->products->ofReferenceInCompany($reference, $company->getId())
            ?? throw new RowRejected('product_reference', \sprintf('The company has no product referenced "%s". Import the products first.', $reference), 'unknown_product', ['reference' => $reference]);

        // A product merged away is bought as the product kept, which holds its codes and vendors now.
        return $product->standingFor();
    }

    /** @throws RowRejected */
    private function vendorOf(Company $company, ImportRecord $record): Vendor
    {
        $number = $record->value('vendor_number')
            ?? throw new RowRejected('vendor_number', 'Every row names a vendor by its number.', 'value_required');

        return $this->vendors->ofNumberInCompany($number, $company->getId())
            ?? throw new RowRejected('vendor_number', \sprintf('The company has no supplier numbered "%s".', $number), 'unknown_vendor', ['number' => $number]);
    }
}
