<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Domain\Model;

use App\Module\Inventory\Domain\Exception\InvalidStockMovement;
use App\Module\Inventory\Domain\Exception\StockMovementCostKnown;
use App\Module\Inventory\Domain\Exception\StockMovementNotTakenBack;
use App\Module\Inventory\Domain\ValueObject\ReceiptDocument;
use App\Module\Inventory\Domain\ValueObject\RunningValue;
use App\Module\Inventory\Domain\ValueObject\StockLossReason;
use App\Module\Inventory\Domain\ValueObject\StockMovementKind;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductKind;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Shared\Domain\Service\CompanyOwned;
use App\Shared\Domain\Service\TypedText;
use App\Tenancy\Domain\Model\Company;
use BcMath\Number;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Goods moving in or out of a location (docs/SPEC.md § 4 stock_movement), never changed once written: the stock of a
 * product at a location is the sum of its movements. The quantity is signed, in the product's unit, kept with three
 * decimals and never finer than the unit counts. A movement says where it came from: a receipt or a count someone
 * recorded, or a delivery note. A delivery note moves a product from a location at most once each way and lot, which
 * the unique source key holds even if its event arrives twice.
 */
#[ORM\Entity]
#[ORM\Table(name: 'stock_movement')]
#[ORM\Index(name: 'idx_stock_movement_company', columns: ['company_id'])]
#[ORM\Index(name: 'idx_stock_movement_moved', columns: ['company_id', 'at', 'id'])]
#[ORM\Index(name: 'idx_stock_movement_product', columns: ['product_id'])]
#[ORM\Index(name: 'idx_stock_movement_location', columns: ['location_id'])]
#[ORM\Index(name: 'idx_stock_movement_lot', columns: ['lot_id'])]
#[ORM\Index(name: 'idx_stock_movement_counts', columns: ['product_id', 'location_id', 'at'], options: ['where' => "((source_type)::text = 'count'::text)"])]
#[ORM\Index(name: 'idx_stock_movement_reverses', columns: ['reverses_source_id'], options: ['where' => '(reverses_source_id IS NOT NULL)'])]
#[ORM\Index(name: 'idx_stock_movement_vendor', columns: ['vendor_id'])]
#[ORM\Index(name: 'idx_stock_movement_import_run', columns: ['import_run_id'], options: ['where' => '(import_run_id IS NOT NULL)'])]
#[ORM\UniqueConstraint(name: 'uniq_stock_movement_reverses_movement', columns: ['reverses_movement_id'], options: ['where' => '(reverses_movement_id IS NOT NULL)'])]
#[ORM\UniqueConstraint(name: 'uniq_stock_movement_source', columns: ['source_type', 'source_id', 'product_id', 'location_id', 'kind', 'lot_id', 'source_part'], options: ['where' => '(source_id IS NOT NULL)'])]
class StockMovement implements CompanyOwned
{
    public const string SOURCE_RECEIPT = 'receipt';
    public const string SOURCE_COUNT = 'count';
    public const string SOURCE_DELIVERY_NOTE = 'delivery_note';
    public const string SOURCE_INVOICE = 'invoice';
    public const string SOURCE_CREDIT_NOTE = 'credit_note';
    public const string SOURCE_MOVE = 'move';
    public const string SOURCE_LOSS = 'loss';
    /** The share of a late receipt cost that went with the goods already gone: no quantity, only a value. */
    public const string SOURCE_COST_CORRECTION = 'cost_correction';
    /** Goods a product merged away held, carried to the product kept, or back when the merge is undone. */
    public const string SOURCE_MERGE = 'merge';
    /** What an import wrote, taken back by « Annuler cet import »: the movement stands, this one goes the other way. */
    public const string SOURCE_IMPORT_UNDO = 'import_undo';
    /** What an import's undo took back, given again when « Récemment supprimés » restores it. */
    public const string SOURCE_IMPORT_REDO = 'import_redo';
    /** A movement a person recorded by mistake, taken back by « Annuler ce mouvement »: it names the one it takes back. */
    public const string SOURCE_REVERSAL = 'reversal';
    public const int NOTE_MAX = 500;
    public const int QUANTITY_DECIMALS = 3;
    private const string QUANTITY = '/^(-?)(0|[1-9][0-9]{0,10})(?:\.([0-9]{1,3}))?$/D';

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(name: 'product_id', nullable: false)]
    private Product $product;

    #[ORM\ManyToOne(targetEntity: StockLocation::class)]
    #[ORM\JoinColumn(name: 'location_id', nullable: false)]
    private StockLocation $location;

    /** The lot it moved, for a product tracked by lot or serial number; none otherwise (docs/SPEC.md § 7, 2026-09-23 02:40). */
    #[ORM\ManyToOne(targetEntity: StockLot::class)]
    #[ORM\JoinColumn(name: 'lot_id', nullable: true)]
    private ?StockLot $lot;

    #[ORM\Column(length: 16, enumType: StockMovementKind::class)]
    private StockMovementKind $kind;

    /** @var numeric-string */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    private string $quantity;

    #[ORM\Column(length: 32)]
    private string $sourceType;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $sourceId;

    /**
     * Which of its document's movements of one product, place and lot it is, from 0: a credit note whose goods come back
     * in several times, as the sales it corrects are moved, writes one a time, and the unique key still holds each once.
     */
    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $sourcePart = 0;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $recordedBy;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $at;

    /** Why goods were written off; set on a loss alone. */
    #[ORM\Column(length: 16, nullable: true, enumType: StockLossReason::class)]
    private ?StockLossReason $reason = null;

    #[ORM\Column(length: self::NOTE_MAX, nullable: true)]
    private ?string $note = null;

    /**
     * What one unit was valued at when it moved, four decimals; null while no cost is known for the product.
     *
     * @var numeric-string|null
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 15, scale: 4, nullable: true)]
    private ?string $unitCost = null;

    /**
     * What this movement adds to the stock's worth beyond quantity times cost: goods coming in to fill a stock that was
     * below nothing set its worth at their own cost (RunningValue). Seven decimals; null for every other movement.
     *
     * @var numeric-string|null
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 30, scale: 7, nullable: true)]
    private ?string $revaluation = null;

    /** Whether somebody typed the cost, as opposed to the average a movement without one is valued at. */
    #[ORM\Column(options: ['default' => false])]
    private bool $costTyped = false;

    /**
     * Who typed the cost, when it was not who recorded the movement: a cost entered or put right afterwards. On a
     * receipt's correction, who had typed the cost it replaced.
     */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $costTypedBy = null;

    /**
     * On a receipt's correction alone, the unit cost it replaced; none when the receipt had none yet.
     *
     * @var numeric-string|null
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 15, scale: 4, nullable: true)]
    private ?string $costReplaced = null;

    /** A receipt recorded by someone who may not read costs, valued at the average until a cost reader enters its cost. */
    #[ORM\Column(options: ['default' => false])]
    private bool $costToComplete = false;

    /**
     * The half of a move or a carry that left, for the half that arrives: the goods are the same, so they arrive at the
     * cost they left at. Valued by the average instead, the arriving half found the stock the leaving half had just
     * emptied and took the cost price, or nothing. Only ever set on a move or a carry being written, never stored.
     */
    private ?self $leftAs = null;

    /** The vendor a receipt came from, when it names one; the vendor kept, its movements keep it, a deleted one leaves none. */
    #[ORM\ManyToOne(targetEntity: Vendor::class)]
    #[ORM\JoinColumn(name: 'vendor_id', nullable: true, onDelete: 'SET NULL')]
    private ?Vendor $vendor = null;

    /** The number on the vendor's own delivery note or invoice, as the person read it. */
    #[ORM\Column(length: ReceiptDocument::REFERENCE_MAX, nullable: true)]
    private ?string $supplierReference = null;

    /** The day the goods arrived, which is not always the day somebody typed them in. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $receivedOn = null;

    /**
     * What this movement takes back, by its id: the invoice whose sale a credit note's goods come back from; for an
     * import's undo and the bin's restore of it, the movement the file wrote; none otherwise. The file's movement is not
     * `reverses`, which is taken back once for good: an import may be undone, restored and undone again.
     */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $reversesSourceId = null;

    /**
     * The import whose file wrote this receipt or count, when one did: the movement stays what it is, and reads as the
     * file's. An id rather than a relation, as `recordedBy` is: the import engine is not this module's to map.
     */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $importRunId = null;

    /**
     * The unit the quantity counts, the product's as it moved; none on one written before it was kept, an import's undo aside. An id
     * rather than a relation: it is only compared, and never read to anybody.
     */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $unitId;

    /** The movement this one takes back, for « Annuler ce mouvement »; each is taken back once, which the index holds. */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'reverses_movement_id', nullable: true)]
    private ?self $reverses = null;

    /**
     * @param numeric-string $quantity signed, with three decimals
     *
     * @throws InvalidStockMovement
     */
    private function __construct(Product $product, StockLocation $location, ?StockLot $lot, StockMovementKind $kind, string $quantity, string $sourceType, ?Uuid $sourceId, ?Uuid $recordedBy, \DateTimeImmutable $now)
    {
        self::lotOf($product, $lot);
        if (ProductKind::Goods !== $product->getDetails()->kind) {
            throw new InvalidStockMovement('productId', \sprintf('The product %s is a service: only goods are kept in stock.', $product->getReference()), reason: 'not_stocked');
        }
        if (!$location->getCompany()->getId()->equals($product->getCompany()->getId())) {
            throw new InvalidStockMovement('locationId', 'Goods move in a location of their own company.', reason: 'invalid_location');
        }
        $this->id = Uuid::v7();
        $this->company = $product->getCompany();
        $this->product = $product;
        $this->location = $location;
        $this->lot = $lot;
        $this->kind = $kind;
        $this->quantity = $quantity;
        $this->unitId = $product->getUnit()->getId();
        $this->sourceType = $sourceType;
        $this->sourceId = $sourceId;
        $this->recordedBy = $recordedBy;
        $this->at = $now;
    }

    /**
     * Goods arriving; `$sourceId` is the receipt line of an order to a vendor they arrived against, none for goods
     * received at the stock itself.
     *
     * @throws InvalidStockMovement
     */
    public static function receipt(Product $product, StockLocation $location, string $quantity, ?Uuid $recordedBy, \DateTimeImmutable $now, ?StockLot $lot = null, ?string $unitCost = null, ?ReceiptDocument $document = null, bool $costToComplete = false, ?Uuid $sourceId = null): self
    {
        $receipt = new self($product, $location, $lot, StockMovementKind::In, self::onePieceOfASerial($product, self::quantity($quantity, $product, false)), self::SOURCE_RECEIPT, $sourceId, $recordedBy, $now);
        if (null !== $unitCost) {
            $receipt->unitCost = self::cost($unitCost);
            $receipt->costTyped = true;
        }
        $receipt->costToComplete = $costToComplete && null === $unitCost;
        if (null !== $document) {
            // The company's own day decides what is still to come, wherever the server is.
            $today = $now->setTimezone(new \DateTimeZone($product->getCompany()->getTimezone()))->format('Y-m-d');
            if (null !== $document->receivedOn && $document->receivedOn->format('Y-m-d') > $today) {
                throw new InvalidStockMovement('receivedOn', 'Goods cannot have arrived on a day that has not come yet.', reason: 'after_today');
            }
            $receipt->vendor = $document->vendor;
            $receipt->supplierReference = $document->supplierReference;
            $receipt->receivedOn = $document->receivedOn;
        }

        return $receipt;
    }

    /**
     * What a count found against the stock expected there: the difference, signed, recorded even when there is none.
     *
     * @param numeric-string $expected the stock at the location before the count, "12.000"
     *
     * @throws InvalidStockMovement
     */
    public static function count(Product $product, StockLocation $location, string $counted, string $expected, ?Uuid $recordedBy, \DateTimeImmutable $now, ?StockLot $lot = null): self
    {
        $found = self::quantity($counted, $product, true);
        if (ProductTracking::Serial === $product->getTracking() && 1 === new Number($found)->compare(1)) {
            throw new InvalidStockMovement('quantity', 'A serial number is one piece: a count finds it or not.', reason: 'serial_counted');
        }
        $difference = new Number($found)->sub(new Number($expected))->value;

        return new self($product, $location, $lot, StockMovementKind::Adjustment, $difference, self::SOURCE_COUNT, null, $recordedBy, $now);
    }

    /**
     * What « Stock remis à zéro » writes: whatever was held at a place counted to nothing, a shortage included, naming
     * the erasure it came with. Taken as it was held, whatever the unit counts today.
     *
     * @param numeric-string $held signed, "12.000"
     *
     * @throws InvalidStockMovement
     */
    public static function countedByErasure(Product $product, StockLocation $location, string $held, Uuid $erasureId, Uuid $recordedBy, \DateTimeImmutable $now, ?StockLot $lot = null): self
    {
        return new self($product, $location, $lot, StockMovementKind::Adjustment, new Number('0.000')->sub($held)->value, self::SOURCE_COUNT, $erasureId, $recordedBy, $now);
    }

    /** @throws InvalidStockMovement */
    public static function delivery(Product $product, StockLocation $location, string $quantity, Uuid $deliveryNoteId, \DateTimeImmutable $now, ?StockLot $lot = null): self
    {
        return self::goodsOut($product, $location, $quantity, self::SOURCE_DELIVERY_NOTE, $deliveryNoteId, $now, $lot);
    }

    /**
     * Goods an invoice sold that no delivery note handed over.
     *
     * @throws InvalidStockMovement
     */
    public static function sale(Product $product, StockLocation $location, string $quantity, Uuid $invoiceId, \DateTimeImmutable $now, ?StockLot $lot = null): self
    {
        return self::goodsOut($product, $location, $quantity, self::SOURCE_INVOICE, $invoiceId, $now, $lot);
    }

    /** @throws InvalidStockMovement */
    private static function goodsOut(Product $product, StockLocation $location, string $quantity, string $sourceType, Uuid $sourceId, \DateTimeImmutable $now, ?StockLot $lot): self
    {
        $out = new Number(self::quantity($quantity, $product, false))->mul(-1)->value;

        return new self($product, $location, $lot, StockMovementKind::Out, $out, $sourceType, $sourceId, null, $now);
    }

    /**
     * Goods taken out of one location and into another inside the same establishment (§ 7 2026-09-19 23:25), as ONE
     * operation: the two movements are made together and share a move id, so neither half can exist without the
     * other and a list can show them as the single move they are.
     *
     * Between establishments comes later, with the transport document it needs.
     *
     * @return array{self, self} what left, then what arrived
     *
     * @throws InvalidStockMovement
     */
    public static function move(Product $product, StockLocation $from, StockLocation $to, string $quantity, ?Uuid $recordedBy, \DateTimeImmutable $now, ?StockLot $lot = null): array
    {
        if ($from->getId()->equals($to->getId())) {
            throw new InvalidStockMovement('toLocationId', 'Goods already at a location have not moved: choose another one.', reason: 'same_location');
        }
        if (!$from->getEstablishment()->getId()->equals($to->getEstablishment()->getId())) {
            throw new InvalidStockMovement('toLocationId', 'A move stays inside one establishment.', reason: 'other_establishment');
        }
        $moved = self::onePieceOfASerial($product, self::quantity($quantity, $product, false));
        $moveId = Uuid::v7();

        $out = new self($product, $from, $lot, StockMovementKind::Out, new Number($moved)->mul(-1)->value, self::SOURCE_MOVE, $moveId, $recordedBy, $now);
        $in = new self($product, $to, $lot, StockMovementKind::In, $moved, self::SOURCE_MOVE, $moveId, $recordedBy, $now);
        $in->leftAs = $out;

        return [$out, $in];
    }

    /**
     * Goods written off with the reason they left under (§ 7 2026-09-19 23:25): out of the stock with no document, so
     * the reason and an optional note are what a report has to tell a breakage from a theft.
     *
     * @throws InvalidStockMovement
     */
    public static function loss(Product $product, StockLocation $location, string $quantity, StockLossReason $reason, ?string $note, ?Uuid $recordedBy, \DateTimeImmutable $now, ?StockLot $lot = null): self
    {
        $note = null === $note ? null : TypedText::trimmed($note);
        if (null !== $note && mb_strlen($note) > self::NOTE_MAX) {
            throw new InvalidStockMovement('note', \sprintf('A note is at most %d characters.', self::NOTE_MAX), reason: 'invalid_text', params: ['max' => self::NOTE_MAX]);
        }
        $lost = self::onePieceOfASerial($product, self::quantity($quantity, $product, false));
        $loss = new self($product, $location, $lot, StockMovementKind::Out, new Number($lost)->mul(-1)->value, self::SOURCE_LOSS, null, $recordedBy, $now);
        $loss->reason = $reason;
        $loss->note = '' === $note ? null : $note;

        return $loss;
    }

    /**
     * What one product held at one place and lot, carried to another as ONE operation: a merge, or its undo. The first
     * half takes the quantity off the one, the second gives it to the other at the cost it left at, as a move's halves
     * do, and both are saved in that order. A shortage is carried as goods are, the halves then reversed in sign.
     *
     * @param numeric-string      $quantity signed, what reaches `$to`
     * @param numeric-string|null $unitCost what the leaving half is worth a unit, when it must be that rather than the average
     *
     * @return array{self, self} what left `$from`, then what reached `$to`
     *
     * @throws InvalidStockMovement
     */
    public static function carried(Product $from, ?StockLot $fromLot, Product $to, ?StockLot $toLot, StockLocation $location, string $quantity, Uuid $sourceId, ?Uuid $recordedBy, \DateTimeImmutable $now, ?string $unitCost = null): array
    {
        $carried = new Number('0.000')->add($quantity);
        if (0 === $carried->compare(0)) {
            throw new \LogicException('Nothing held is nothing carried.');
        }
        $arrives = 1 === $carried->compare(0);

        $leaving = new self($from, $location, $fromLot, $arrives ? StockMovementKind::Out : StockMovementKind::In, $carried->mul(-1)->value, self::SOURCE_MERGE, $sourceId, $recordedBy, $now);
        $arriving = new self($to, $location, $toLot, $arrives ? StockMovementKind::In : StockMovementKind::Out, $carried->value, self::SOURCE_MERGE, $sourceId, $recordedBy, $now);
        if (null !== $unitCost) {
            $leaving->unitCost = self::cost($unitCost);
        }
        $arriving->leftAs = $leaving;

        return [$leaving, $arriving];
    }

    /**
     * A movement taken back exactly: the same goods the other way, worth what they moved at, any revaluation they made
     * undone with them, so the stock and its worth read as before. An import's undo writes one, and the bin's restore
     * one of that one.
     *
     * @throws InvalidStockMovement
     */
    public static function reversal(self $movement, string $sourceType, Uuid $sourceId, ?Uuid $recordedBy, \DateTimeImmutable $now): self
    {
        if (!\in_array($sourceType, [self::SOURCE_IMPORT_UNDO, self::SOURCE_IMPORT_REDO], true)) {
            throw new \LogicException(\sprintf('A movement is taken back by an import\'s undo or its restore, not by %s.', $sourceType));
        }

        $reversal = self::opposite($movement, $sourceType, $sourceId, $recordedBy, $now);
        $reversal->reversesSourceId = self::SOURCE_IMPORT_REDO === $sourceType ? $movement->reversesSourceId : $movement->id;

        return $reversal;
    }

    /**
     * « Annuler ce mouvement »: a receipt, a loss or one half of a move a person recorded by mistake, taken back by the
     * same goods the other way at what they moved at, naming the movement and who took it back. The movement stays.
     *
     * @param bool $withItsReceipt whether the order's receipt it came with is cancelled, which alone takes such goods back
     *
     * @throws StockMovementNotTakenBack when it is not one a person recorded, or was written to correct another
     * @throws InvalidStockMovement
     */
    public static function takenBack(self $movement, ?Uuid $recordedBy, \DateTimeImmutable $now, bool $withItsReceipt = false): self
    {
        $refused = $movement->whyNotTakenBack($withItsReceipt);
        if (null !== $refused) {
            throw new StockMovementNotTakenBack($refused, \sprintf('A movement of %s from %s is not taken back here.', $movement->sourceType, $movement->product->getReference()));
        }
        $reversal = self::opposite($movement, self::SOURCE_REVERSAL, null, $recordedBy, $now);
        $reversal->reverses = $movement;

        return $reversal;
    }

    /**
     * « Annuler l'effacement » of a stock counted to zero: the one count taken back, since nobody counted anything, by
     * the same goods the other way at what they left at.
     *
     * @throws InvalidStockMovement
     */
    public static function erasureTakenBack(self $count, Uuid $recordedBy, \DateTimeImmutable $now): self
    {
        if (self::SOURCE_COUNT !== $count->sourceType || null === $count->sourceId) {
            throw new \LogicException('Only what an erasure counted to zero is taken back with it.');
        }
        $reversal = self::opposite($count, self::SOURCE_REVERSAL, null, $recordedBy, $now);
        $reversal->reverses = $count;

        return $reversal;
    }

    /**
     * Why « Annuler ce mouvement » does not take this one back, as the screen words it, or none: a count is put right by
     * counting again (taking it back would bring back the figure it corrected), a file's movement by « Annuler cet
     * import », goods an order received by cancelling the receipt, and what a document, a merge or a correction wrote by
     * the document or the act that wrote it.
     */
    public function whyNotTakenBack(bool $withItsReceipt = false): ?string
    {
        if (null !== $this->importRunId) {
            return 'import_undo';
        }

        return match ($this->sourceType) {
            self::SOURCE_COUNT => 'count_again',
            self::SOURCE_RECEIPT => null === $this->sourceId || $withItsReceipt ? null : 'receipt_undo',
            self::SOURCE_LOSS => null === $this->sourceId ? null : 'not_reversible',
            self::SOURCE_MOVE => null,
            default => 'not_reversible',
        };
    }

    /** Whether its product is still what moved: goods, counted in the same unit and told apart the same way. */
    public function stillFitsItsProduct(): bool
    {
        return ProductKind::Goods === $this->product->getDetails()->kind
            && (null === $this->unitId || $this->unitId->equals($this->product->getUnit()->getId()))
            && (null === $this->lot) === (ProductTracking::None === $this->product->getTracking());
    }

    /** The movement this one takes back by « Annuler ce mouvement »; none for any other. */
    public function getReverses(): ?self
    {
        return $this->reverses;
    }

    /** @throws InvalidStockMovement */
    private static function opposite(self $movement, string $sourceType, ?Uuid $sourceId, ?Uuid $recordedBy, \DateTimeImmutable $now): self
    {
        $back = new Number($movement->quantity)->mul(-1);
        if (0 === $back->compare(0)) {
            throw new \LogicException('A movement of nothing has nothing to take back.');
        }
        $kind = match ($movement->kind) {
            StockMovementKind::In => StockMovementKind::Out,
            StockMovementKind::Out => StockMovementKind::In,
            StockMovementKind::Adjustment => StockMovementKind::Adjustment,
        };
        $reversal = new self($movement->product, $movement->location, $movement->lot, $kind, $back->round(self::QUANTITY_DECIMALS)->value, $sourceType, $sourceId, $recordedBy, $now);
        $reversal->unitCost = $movement->unitCost;
        $reversal->revaluation = null === $movement->revaluation ? null : new Number('0.0000000')->sub(new Number($movement->revaluation))->value;

        return $reversal;
    }

    /**
     * The goods a delivery note took out of one place and lot, back where they were: the note was cancelled. A product
     * merged away since holds nothing any more: they come back to the product kept, in its lot of the same code, with
     * what the note took of the product kept itself.
     *
     * @param non-empty-list<self> $deliveries what one note took out of one product, or of those merged into it since, at one place and lot
     *
     * @throws InvalidStockMovement
     */
    public static function returnOfNote(array $deliveries, \DateTimeImmutable $now, ?StockLot $lotKept = null): self
    {
        $first = $deliveries[0];
        foreach ($deliveries as $delivery) {
            if (StockMovementKind::Out !== $delivery->kind || self::SOURCE_DELIVERY_NOTE !== $delivery->sourceType || null === $delivery->sourceId || true !== $first->sourceId?->equals($delivery->sourceId)) {
                throw new \LogicException('Only what one delivery note took out is returned.');
            }
        }
        [$taken, $unitCost] = self::takenOut($deliveries);
        [$product, $lot] = self::standing($first->product, $first->lot, $lotKept);

        $return = new self($product, $first->location, $lot, StockMovementKind::In, $taken->value, self::SOURCE_DELIVERY_NOTE, $first->sourceId, null, $now);
        // The goods come back worth what they left at, whatever the average has become since.
        $return->unitCost = $unitCost;

        return $return;
    }

    /**
     * How much movements out of one product at one place and lot took, and what a unit of it left at, weighed by quantity;
     * null when none of them carries a cost.
     *
     * @param non-empty-list<self> $out
     *
     * @return array{Number, numeric-string|null}
     */
    private static function takenOut(array $out): array
    {
        $first = $out[0];
        $taken = new Number('0.000');
        $valued = new Number(0);
        $amount = new Number(0);
        foreach ($out as $each) {
            if ($each->product->standingFor() !== $first->product->standingFor() || $each->location !== $first->location || $each->lot?->getCode() !== $first->lot?->getCode()) {
                throw new \LogicException('A return comes back to one product at one place and lot.');
            }
            $quantity = new Number($each->quantity)->mul(-1);
            $taken = $taken->add($quantity);
            if (null !== $each->unitCost) {
                $valued = $valued->add($quantity);
                $amount = $amount->add($quantity->mul($each->unitCost));
            }
        }

        return [$taken, 1 === $valued->compare(0) ? new Number('0.0000')->add($amount->div($valued, 10)->round(4))->value : null];
    }

    /**
     * Part of what an invoice sold, back where it left from: a credit note returned it. What it sold left through the
     * invoice itself or through the delivery notes it was built from (docs/SPEC.md § 7, audit 2026-10-06 E-5), so the
     * goods come back from every such sale of one product at one place and lot, worth what they left at weighed by
     * quantity, and name the invoice so what was already returned is counted against it. A credit note's returns of a
     * product at one place and lot are numbered from 0, which the unique source key holds: a second one is written only
     * for what had not left yet when the first was.
     *
     * @param non-empty-list<self> $sales what the invoice, or a delivery note it was built from, took out of one product at one place and lot,
     *                                    the product merged away since or the one kept: the goods come back to the product kept, in its lot of the code
     *
     * @throws InvalidStockMovement when the quantity is not a positive number the unit counts, or is more than the sales took
     */
    public static function returnOfSales(array $sales, string $quantity, Uuid $creditNoteId, Uuid $invoiceId, \DateTimeImmutable $now, ?StockLot $lotKept = null, int $part = 0): self
    {
        $first = $sales[0];
        foreach ($sales as $sale) {
            if (StockMovementKind::Out !== $sale->kind || !\in_array($sale->sourceType, [self::SOURCE_INVOICE, self::SOURCE_DELIVERY_NOTE], true) || null === $sale->sourceId) {
                throw new \LogicException('Only what an invoice or its delivery notes took out is returned by a credit note.');
            }
        }
        [$taken, $unitCost] = self::takenOut($sales);
        $back = self::quantity($quantity, $first->product, false);
        if (1 === new Number($back)->compare($taken)) {
            throw new InvalidStockMovement('quantity', 'A sale is returned for no more than it took out.', reason: 'above_sold', params: ['quantity' => $taken->round($first->product->getUnit()->getDecimals())->value]);
        }

        [$product, $lot] = self::standing($first->product, $first->lot, $lotKept);
        $return = new self($product, $first->location, $lot, StockMovementKind::In, $back, self::SOURCE_CREDIT_NOTE, $creditNoteId, null, $now);
        $return->unitCost = $unitCost;
        $return->reversesSourceId = $invoiceId;
        $return->sourcePart = $part;

        return $return;
    }

    /**
     * The product goods of `$product` come back to, and the lot: itself and its own lot, or the product it was merged
     * into and that product's lot of the same code, which the caller found.
     *
     * @return array{Product, ?StockLot}
     */
    private static function standing(Product $product, ?StockLot $lot, ?StockLot $lotKept): array
    {
        $standing = $product->standingFor();
        if ($standing === $product || null === $lot) {
            return [$standing, $lot];
        }
        if (null === $lotKept || $lotKept->getCode() !== $lot->getCode()) {
            throw new \LogicException(\sprintf('The lot %s of %s comes back in the lot of that code of %s.', $lot->getCode(), $product->getReference(), $standing->getReference()));
        }

        return [$standing, $lotKept];
    }

    /**
     * A tracked product's movement names its lot, and an untracked one's names none: the table cannot hold this, since
     * it cannot see the product's tracking, so every movement is made through here.
     *
     * @throws InvalidStockMovement
     */
    private static function lotOf(Product $product, ?StockLot $lot): void
    {
        $tracked = ProductTracking::None !== $product->getTracking();
        if ($tracked && null === $lot) {
            throw new InvalidStockMovement('lot', \sprintf('The product %s is tracked by %s: say which one moved.', $product->getReference(), ProductTracking::Serial === $product->getTracking() ? 'serial number' : 'lot'), reason: 'lot_required', params: ['reference' => $product->getReference()]);
        }
        if (!$tracked && null !== $lot) {
            throw new InvalidStockMovement('lot', \sprintf('The product %s is not tracked by lot or serial number: its stock names no lot.', $product->getReference()), reason: 'lot_not_tracked');
        }
        if (null !== $lot && $lot->getProduct() !== $product) {
            throw new InvalidStockMovement('lot', \sprintf('The lot %s is not one of %s.', $lot->getCode(), $product->getReference()), reason: 'lot_of_another', params: ['lot' => $lot->getCode(), 'reference' => $product->getReference()]);
        }
    }

    /**
     * @param numeric-string $quantity
     *
     * @return numeric-string
     *
     * @throws InvalidStockMovement
     */
    private static function onePieceOfASerial(Product $product, string $quantity): string
    {
        if (ProductTracking::Serial === $product->getTracking() && 0 !== new Number($quantity)->compare(1)) {
            throw new InvalidStockMovement('quantity', 'A serial number is one piece: it moves one at a time.', reason: 'serial_one_piece');
        }

        return $quantity;
    }

    /**
     * A quantity of the product, never negative, zero only when a count may find none; with three decimals.
     *
     * @return numeric-string
     */
    private static function quantity(string $quantity, Product $product, bool $zeroAllowed): string
    {
        if (1 !== preg_match(self::QUANTITY, TypedText::trimmed($quantity), $match)) {
            throw new InvalidStockMovement('quantity', 'A quantity is a decimal number with at most eleven digits and three decimals.', reason: 'invalid_quantity');
        }
        [, $sign, $units] = $match;
        $decimals = $match[3] ?? '';
        $unit = $product->getUnit();
        if (\strlen(rtrim($decimals, '0')) > $unit->getDecimals()) {
            throw new InvalidStockMovement('quantity', \sprintf('The unit %s counts with %d decimals.', $unit->getCode(), $unit->getDecimals()), reason: 'quantity_decimals', params: ['unit' => $unit->getName(), 'decimals' => $unit->getDecimals()]);
        }
        $zero = '' === trim($units.$decimals, '0');
        if (('-' === $sign && !$zero) || ($zero && !$zeroAllowed)) {
            throw new InvalidStockMovement('quantity', $zeroAllowed ? 'A count finds zero or more.' : 'Goods move by a positive quantity.', reason: $zeroAllowed ? 'count_negative' : 'quantity_not_positive');
        }

        $normalized = $units.'.'.str_pad($decimals, self::QUANTITY_DECIMALS, '0');
        if (!is_numeric($normalized)) {
            throw new \LogicException(\sprintf('The quantity %s was not normalized to a number.', $normalized));
        }

        return $normalized;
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

    public function getLocation(): StockLocation
    {
        return $this->location;
    }

    public function getLot(): ?StockLot
    {
        return $this->lot;
    }

    public function getKind(): StockMovementKind
    {
        return $this->kind;
    }

    public function isCostTyped(): bool
    {
        return $this->costTyped;
    }

    public function isCostToComplete(): bool
    {
        return $this->costToComplete;
    }

    /**
     * A cost reader enters the cost of a receipt left « à compléter »: it is worth that from then on, and lifts a stock
     * that was below nothing as it would have at that cost.
     *
     * @param RunningValue $before the product's valued stock before this receipt
     *
     * @throws InvalidStockMovement
     * @throws StockMovementCostKnown
     */
    public function costEntered(string $unitCost, RunningValue $before, ?Uuid $typedBy = null): void
    {
        if (!$this->costToComplete) {
            throw new StockMovementCostKnown('Only a receipt whose cost was left to a cost reader takes one afterwards.', 'receipt_cost_known');
        }
        $this->costToComplete = false;
        $this->costs(self::cost($unitCost), $before, $typedBy);
    }

    /**
     * A cost reader puts right the cost of a receipt that has one: it is worth that from then on, exactly as if it had
     * been typed so. What it was worth before is kept by the correction written beside it ({@see costCorrection}).
     *
     * @param RunningValue $before the product's valued stock before this receipt
     *
     * @throws InvalidStockMovement
     * @throws StockMovementCostKnown
     */
    public function costPutRight(string $unitCost, RunningValue $before, ?Uuid $typedBy): void
    {
        if (self::SOURCE_RECEIPT !== $this->sourceType) {
            throw new \LogicException('Only a receipt has a cost somebody puts right.');
        }
        if ($this->costToComplete) {
            throw new StockMovementCostKnown('A receipt whose cost was left to a cost reader has none to put right: it is entered.', 'receipt_cost_waited');
        }
        $cost = self::cost($unitCost);
        if (null !== $this->unitCost && 0 === new Number($cost)->compare($this->unitCost)) {
            throw new InvalidStockMovement('unitCost', 'The receipt already costs that.', reason: 'receipt_cost_same');
        }
        $this->costs($cost, $before, $typedBy);
    }

    /** @param numeric-string $unitCost */
    private function costs(string $unitCost, RunningValue $before, ?Uuid $typedBy): void
    {
        $this->unitCost = $unitCost;
        $this->costTyped = true;
        $this->costTypedBy = $typedBy;
        $this->revaluation = $before->revaluationFor($this->quantity, $unitCost);
    }

    /** Who typed the cost it has; none when nobody did, the average having been taken. */
    public function getCostTypedBy(): ?Uuid
    {
        return $this->costTyped ? $this->costTypedBy ?? $this->recordedBy : null;
    }

    /**
     * @return numeric-string
     *
     * @throws InvalidStockMovement
     */
    private static function cost(string $unitCost): string
    {
        if (1 !== preg_match('/^(0|[1-9][0-9]{0,10})(?:\.([0-9]{1,4}))?$/D', TypedText::trimmed($unitCost), $match)) {
            throw new InvalidStockMovement('unitCost', 'A cost is an amount from zero with at most four decimals.', reason: 'invalid_price');
        }
        $normalized = $match[1].'.'.str_pad($match[2] ?? '', 4, '0');
        if (!is_numeric($normalized)) {
            throw new \LogicException(\sprintf('The cost %s was not normalized to a number.', $normalized));
        }

        return new Number($normalized)->value;
    }

    /** Marks a receipt or a count as written by the import kept under that id; anything else no file writes. */
    public function importedBy(Uuid $runId): void
    {
        if (!\in_array($this->sourceType, [self::SOURCE_RECEIPT, self::SOURCE_COUNT], true)) {
            throw new \LogicException('Only a receipt or a count is written by an import.');
        }
        $this->importRunId = $runId;
    }

    public function getImportRunId(): ?Uuid
    {
        return $this->importRunId;
    }

    /** Which of its document's movements of one product, place and lot it is, from 0. */
    public function getSourcePart(): int
    {
        return $this->sourcePart;
    }

    /** The invoice whose sale this movement takes back; none for any other movement. */
    public function getReversesSourceId(): ?Uuid
    {
        return $this->reversesSourceId;
    }

    /**
     * Values a movement that came with no cost: what it moves is worth this much a unit. Never changes one that has it.
     *
     * @param numeric-string $unitCost
     */
    public function valuedAt(string $unitCost): void
    {
        $this->unitCost ??= $unitCost;
    }

    /** @param numeric-string $amount */
    public function revaluedBy(string $amount): void
    {
        $this->revaluation ??= $amount;
    }

    /**
     * A receipt's late cost booked against the cost of sales on the day it is entered (docs/SPEC.md § 7, the B-F4
     * ruling): it moves no goods and takes that much off the stock's value, once per receipt.
     *
     * @param numeric-string $amount what went with the goods gone, signed: a cost entered below the provisional one gives back
     *
     * @throws InvalidStockMovement
     */
    public static function costOfSalesCorrection(self $receipt, string $amount, ?Uuid $recordedBy, \DateTimeImmutable $now): self
    {
        $correction = new self($receipt->product, $receipt->location, $receipt->lot, StockMovementKind::Adjustment, '0.000', self::SOURCE_COST_CORRECTION, $receipt->id, $recordedBy, $now);
        $correction->unitCost = $receipt->unitCost;
        $correction->revaluation = new Number('0.0000000')->sub(new Number($amount))->value;

        return $correction;
    }

    /**
     * What putting a receipt's cost right replaced, kept beside it on the day it was: the unit cost it had, who had typed
     * it, and what of the difference went with the goods gone since, taken off the stock's value (nothing when none
     * went). It moves no goods, and each is numbered from 1 after its receipt, whose late cost is the part 0.
     *
     * @param int                 $rank     which correction of the receipt it is, from 1
     * @param numeric-string|null $replaced the unit cost the receipt had
     * @param Uuid|null           $hadTyped who had typed that cost
     * @param numeric-string|null $amount   what went with the goods gone, signed
     *
     * @throws InvalidStockMovement
     */
    public static function costCorrection(self $receipt, int $rank, ?string $replaced, ?Uuid $hadTyped, ?string $amount, ?Uuid $recordedBy, \DateTimeImmutable $now): self
    {
        $correction = self::costOfSalesCorrection($receipt, $amount ?? '0', $recordedBy, $now);
        $correction->sourcePart = $rank;
        $correction->costReplaced = $replaced;
        $correction->costTypedBy = $hadTyped;

        return $correction;
    }

    /** Whether it keeps a cost somebody put right, rather than the share a late cost booked. */
    public function putsCostRight(): bool
    {
        return self::SOURCE_COST_CORRECTION === $this->sourceType && 0 < $this->sourcePart;
    }

    /** @return numeric-string|null on a correction, the unit cost it replaced */
    public function getCostReplaced(): ?string
    {
        return $this->costReplaced;
    }

    /** On a correction, who had typed the cost it replaced; none when nobody had. */
    public function getReplacedCostTypedBy(): ?Uuid
    {
        return $this->putsCostRight() ? $this->costTypedBy : null;
    }

    /**
     * What the goods gone since took of the cost of a receipt now taken back (`LateCost::takenBackShare`), put back on the
     * stock's value on the day it is: it moves no goods, and names the movement that took the receipt back.
     *
     * @param numeric-string $amount signed: a receipt typed below what the goods cost takes off
     *
     * @throws InvalidStockMovement
     */
    public static function costGivenBack(self $reversal, string $amount): self
    {
        $correction = new self($reversal->product, $reversal->location, $reversal->lot, StockMovementKind::Adjustment, '0.000', self::SOURCE_COST_CORRECTION, $reversal->id, $reversal->recordedBy, $reversal->at);
        $correction->unitCost = $reversal->unitCost;
        $correction->revaluation = new Number('0.0000000')->add($amount)->value;

        return $correction;
    }

    /** @return numeric-string what the movement adds to the stock's value, seven decimals; nothing when it has no cost */
    public function value(): string
    {
        if (null === $this->unitCost) {
            return '0.0000000';
        }

        return new Number('0.0000000')->add(new Number($this->quantity)->mul($this->unitCost))->add($this->revaluation ?? '0')->value;
    }

    /** @return numeric-string|null */
    public function getRevaluation(): ?string
    {
        return $this->revaluation;
    }

    public function getVendor(): ?Vendor
    {
        return $this->vendor;
    }

    public function getSupplierReference(): ?string
    {
        return $this->supplierReference;
    }

    public function getReceivedOn(): ?\DateTimeImmutable
    {
        return $this->receivedOn;
    }

    /** @return numeric-string|null */
    public function getUnitCost(): ?string
    {
        return $this->unitCost;
    }

    /** @return numeric-string|null the cost the same goods left at, when this is the arriving half of a move */
    public function costItLeftAt(): ?string
    {
        return $this->leftAs?->getUnitCost();
    }

    /**
     * Signed, with three decimals: "-3.000" took three out.
     *
     * @return numeric-string
     */
    public function getQuantity(): string
    {
        return $this->quantity;
    }

    public function getReason(): ?StockLossReason
    {
        return $this->reason;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function getSourceType(): string
    {
        return $this->sourceType;
    }

    public function getSourceId(): ?Uuid
    {
        return $this->sourceId;
    }

    public function getRecordedBy(): ?Uuid
    {
        return $this->recordedBy;
    }

    public function getAt(): \DateTimeImmutable
    {
        return $this->at;
    }
}
