<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\Module\Inventory\Domain\Model\StockLot;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Module\Inventory\Domain\ValueObject\NamedLot;
use App\Module\Inventory\Domain\ValueObject\ReceiptDocument;
use App\Module\Inventory\Infrastructure\ApiPlatform\Payload\StockMovementSearchReader;
use App\Module\Inventory\Infrastructure\ApiPlatform\State\Processor\RecordStockMovementProcessor;
use App\Module\Inventory\Infrastructure\ApiPlatform\State\Processor\TakeBackStockMovementProcessor;
use App\Module\Inventory\Infrastructure\ApiPlatform\State\Provider\StockMovementCollectionProvider;
use App\Shared\Infrastructure\Submissions\Submissions;
use App\Shared\Infrastructure\Validation\Day;
use App\Shared\Infrastructure\Validation\Identifier;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Stock movements, never changed once written. Listed newest first with stock.read, the latest of the company or, with
 * `?productId=`, of one product. Written with stock.write by a person: `receive` adds the quantity at the location,
 * `count` records the difference between the quantity found and the stock there, even none, and `move` takes goods to
 * `toLocationId` inside the same establishment, writing the pair that left and arrived. Only goods whose stock is kept
 * move; a refusal answers 422 naming the field.
 */
#[ApiResource(
    shortName: 'StockMovement',
    operations: [
        new GetCollection(
            uriTemplate: '/companies/{companyId}/stock-movements',
            outputFormats: ['jsonld' => ['application/ld+json']],
            provider: StockMovementCollectionProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
            parameters: [
                'q' => new QueryParameter(schema: ['type' => 'string', 'maxLength' => 100], description: "Words found in the product's reference or name or the location's code or name."),
                'productId[]' => new QueryParameter(schema: ['type' => 'array', 'items' => self::ID], description: 'Several products, OR\'d; a single `productId=…` still works.', constraints: []),
                'locationId[]' => new QueryParameter(schema: ['type' => 'array', 'items' => self::ID], description: 'Several locations, OR\'d, each with every location under it; a single `locationId=…` still works.', constraints: []),
                'kind[]' => new QueryParameter(schema: ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['in', 'out', 'adjustment']]], description: 'Several ways of moving, OR\'d; a single `kind=in` still works.', constraints: []),
                'lot' => new QueryParameter(schema: ['type' => 'string', 'maxLength' => StockLot::CODE_MAX], description: 'Only what moved this lot or serial number, its code matched whole and whatever its case.'),
                'sourceType[]' => new QueryParameter(schema: ['type' => 'array', 'items' => ['type' => 'string', 'enum' => StockMovementSearchReader::SOURCES]], description: 'Several kinds of document, OR\'d; a single `sourceType=receipt` still works.', constraints: []),
                'reason[]' => new QueryParameter(schema: ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['lost', 'broken', 'expired', 'stolen', 'internal_use', 'sample']]], description: 'Several reasons goods were written off, OR\'d; a movement that is not a loss has none.', constraints: []),
                'costToComplete' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['yes', 'no']], description: '`yes`: a receipt whose cost waits to be entered by someone who sees costs; `no`: every other movement.'),
                'withoutStock' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['yes', 'no']], description: '`yes`: a sale or delivery of a product whose stock is kept that left its place below zero, with no count of the product there since; `no`: every other movement.'),
                'movedAt[from]' => new QueryParameter(schema: ['type' => 'string', 'format' => 'date'], description: 'Moved on or after this day, in the company\'s own calendar.'),
                'movedAt[to]' => new QueryParameter(schema: ['type' => 'string', 'format' => 'date'], description: 'Moved on or before this day, in the company\'s own calendar.'),
                'order[movedAt]' => new QueryParameter(schema: self::DIRECTION),
                'order[product]' => new QueryParameter(schema: self::DIRECTION),
                'order[location]' => new QueryParameter(schema: self::DIRECTION),
                'order[kind]' => new QueryParameter(schema: self::DIRECTION),
                'order[quantity]' => new QueryParameter(schema: self::DIRECTION),
                'order[source]' => new QueryParameter(schema: self::DIRECTION),
            ],
        ),
        new Post(
            uriTemplate: '/companies/{companyId}/stock-movements',
            defaults: [Submissions::ROUTE_DEFAULT => true],
            processor: RecordStockMovementProcessor::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
            denormalizationContext: ['groups' => [self::WRITE]],
            validationContext: ['groups' => [self::WRITE]],
        ),
        // « Annuler ce mouvement »: a receipt, a loss or a move taken back by a counter-movement linked to it, with
        // stock.write; the answer is the counter-movement. A movement nothing takes back here, one taken back already
        // or one something stands on answers 409 with its reason; one of nobody, 404.
        new Post(
            uriTemplate: '/companies/{companyId}/stock-movements/{movementId}/reversal',
            status: 201,
            input: false,
            read: false,
            processor: TakeBackStockMovementProcessor::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ]],
        ),
    ],
)]
final class StockMovementResource
{
    private const array DIRECTION = ['type' => 'string', 'enum' => ['asc', 'desc']];
    /** The reasons a loss may name; `StockLossReason` is the truth, and a test keeps the two equal. */
    public const array REASONS = ['lost', 'broken', 'expired', 'stolen', 'internal_use', 'sample'];
    private const array ID = ['type' => 'string', 'format' => 'uuid'];

    public const string READ = 'stock_movement:read';
    public const string WRITE = 'stock_movement:write';
    public const string RECEIVE = 'receive';
    public const string COUNT = 'count';
    public const string MOVE = 'move';
    public const string LOSS = 'loss';

    #[ApiProperty(identifier: false, writable: false)]
    #[Groups([self::READ])]
    public ?string $id = null;

    /** What a person records: goods received, a count of what is there, a move to another location, or a loss. */
    #[ApiProperty(schema: ['type' => 'string', 'enum' => [self::RECEIVE, self::COUNT, self::MOVE, self::LOSS]])]
    #[Assert\Choice(choices: [self::RECEIVE, self::COUNT, self::MOVE, self::LOSS], groups: [self::WRITE], payload: ['reason' => 'invalid_value'])]
    #[Groups([self::WRITE])]
    public string $operation = '';

    #[Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required'])]
    #[Assert\Uuid(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])]
    #[Groups([self::READ, self::WRITE])]
    public string $productId = '';

    #[Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required'])]
    #[Assert\Uuid(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])]
    #[Groups([self::READ, self::WRITE])]
    public string $locationId = '';

    /**
     * Where a move puts the goods; only a move has one. Read back as null, because a movement happens AT one location:
     * the other half of the pair is the one that says where they arrived.
     */
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'format' => 'uuid'])]
    #[Assert\Uuid(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])]
    #[Assert\When(expression: 'this.operation === "'.self::MOVE.'"', constraints: [new Assert\NotBlank(payload: ['reason' => 'value_required'])], groups: [self::WRITE])]
    #[Groups([self::WRITE])]
    public ?string $toLocationId = null;

    /**
     * The lot the goods belong to, for a product tracked by lot or serial number, and none otherwise (docs/SPEC.md
     * § 7, 2026-09-23 02:40): a receipt or a count opens it the first time its code is seen, a move names one there.
     */
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'maxLength' => StockLot::CODE_MAX])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $lotCode = null;

    /** The date the lot's goods are used by, as its label says; given once, and filled in if the lot had none. */
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'format' => 'date'])]
    #[Day(groups: [self::WRITE], payload: ['reason' => 'not_a_date'])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $lotExpiresOn = null;

    /** Why the goods were written off, for a loss alone; read back on that movement and null on every other. */
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'enum' => [...self::REASONS, null]])]
    #[Assert\Choice(choices: self::REASONS, groups: [self::WRITE], payload: ['reason' => 'invalid_value'])]
    #[Assert\When(expression: 'this.operation === "'.self::LOSS.'"', constraints: [new Assert\NotBlank(payload: ['reason' => 'value_required'])], groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $reason = null;

    /** What the person said about the loss, at most 500 characters. */
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'maxLength' => StockMovement::NOTE_MAX])]
    #[Assert\Length(max: StockMovement::NOTE_MAX, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => StockMovement::NOTE_MAX]])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $note = null;

    /**
     * The vendor a receipt came from, the number on the vendor's own delivery note or invoice, and the day the goods
     * arrived: all optional, and only a receipt carries them. A vendor is named while Vendors is switched on; the day
     * is never one still to come.
     */
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'format' => 'uuid'])]
    #[Identifier(groups: [self::WRITE], payload: ['reason' => 'unknown_choice'])]
    #[Assert\When(expression: 'this.operation !== "'.self::RECEIVE.'"', constraints: [new Assert\IsNull(message: 'Only a receipt names a vendor.', payload: ['reason' => 'invalid_value'])], groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $vendorId = null;

    /** The vendor's name, read back so a list says whose goods they were without holding the vendors. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $vendorName = null;

    #[ApiProperty(schema: ['type' => ['string', 'null'], 'maxLength' => ReceiptDocument::REFERENCE_MAX])]
    #[Assert\Length(max: ReceiptDocument::REFERENCE_MAX, groups: [self::WRITE], payload: ['reason' => 'invalid_text', 'params' => ['max' => ReceiptDocument::REFERENCE_MAX]])]
    #[Assert\When(expression: 'this.operation !== "'.self::RECEIVE.'"', constraints: [new Assert\IsNull(message: 'Only a receipt carries a supplier reference.', payload: ['reason' => 'invalid_value'])], groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $supplierReference = null;

    #[ApiProperty(schema: ['type' => ['string', 'null'], 'format' => 'date'])]
    #[Day(groups: [self::WRITE], payload: ['reason' => 'not_a_date'])]
    #[Assert\When(expression: 'this.operation !== "'.self::RECEIVE.'"', constraints: [new Assert\IsNull(message: 'Only a receipt has a day of arrival.', payload: ['reason' => 'invalid_value'])], groups: [self::WRITE])]
    #[Groups([self::READ, self::WRITE])]
    public ?string $receivedOn = null;

    /**
     * For a receipt, where the company's setting offers the choice: the figure to make the product's cost, the weighted
     * average of what came in or the cost typed on this receipt. Ignored where the setting decides, and for a writer
     * who cannot read costs. Written only.
     */
    #[ApiProperty(readable: false, schema: ['type' => ['string', 'null'], 'enum' => ['average', 'last', null]])]
    #[Assert\Choice(choices: ['average', 'last'], groups: [self::WRITE], payload: ['reason' => 'invalid_value'])]
    #[Groups([self::WRITE])]
    public ?string $applyCost = null;

    /**
     * What one unit cost, for a receipt: the stock is valued at the weighted average of what came in. Left out, the
     * receipt is valued at the average of what the product's stock already is, or at its cost price. Written only; the
     * valuation, read with product.cost.read, is where costs are shown.
     */
    #[ApiProperty(readable: false, schema: ['type' => ['string', 'null'], 'maxLength' => 16])]
    #[Groups([self::WRITE])]
    public ?string $unitCost = null;

    /**
     * What the movement moved, named here rather than looked up elsewhere: a product or a location the company has
     * since stopped offering still has its movements, and a list of them has to say whose they are.
     */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $productReference = '';

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $productName = '';

    /**
     * The unit the product is counted in and how many decimals it counts, so a row shows its quantity the way the
     * unit is counted without the screen holding the whole catalogue (docs/SPEC.md § 7, 2026-09-17, ruling 3).
     */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $unitCode = '';

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public int $unitDecimals = 3;

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $locationCode = '';

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $locationName = '';

    #[ApiProperty(writable: false, schema: ['type' => 'string', 'enum' => ['in', 'out', 'adjustment']])]
    #[Groups([self::READ])]
    public string $kind = '';

    /** Written: the quantity received or found, in the product's unit. Read: signed, with three decimals. */
    #[Assert\NotBlank(groups: [self::WRITE], payload: ['reason' => 'value_required'])]
    #[Groups([self::READ, self::WRITE])]
    public string $quantity = '';

    #[ApiProperty(writable: false, schema: ['type' => 'string', 'enum' => [StockMovement::SOURCE_RECEIPT, StockMovement::SOURCE_COUNT, StockMovement::SOURCE_MOVE, StockMovement::SOURCE_LOSS, StockMovement::SOURCE_DELIVERY_NOTE, StockMovement::SOURCE_INVOICE, StockMovement::SOURCE_CREDIT_NOTE, StockMovement::SOURCE_COST_CORRECTION, StockMovement::SOURCE_MERGE, StockMovement::SOURCE_IMPORT_UNDO, StockMovement::SOURCE_IMPORT_REDO, StockMovement::SOURCE_REVERSAL]])]
    #[Groups([self::READ])]
    public string $sourceType = '';

    /** The document that moved the goods: a delivery note's id; null for what a person recorded. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $sourceId = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $recordedBy = null;

    /** When it moved, ISO 8601. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public string $at = '';

    /** Whether somebody typed what one unit cost, as opposed to the average a receipt without one is valued at. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public bool $costTyped = false;

    /**
     * A receipt recorded by someone who could not read costs, whose cost a cost reader is asked to enter (docs/SPEC.md
     * § 7, audit 2026-10-06 C challenge 9).
     */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public bool $costToComplete = false;

    /**
     * A sale or a delivery of a product whose stock is kept that left its place below zero, which no count there has
     * followed since: « Sorties sans stock » (Decisions Log 2026-10-28 00:13). Said by the list, which reads it once for
     * its page; false elsewhere.
     */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public bool $withoutStock = false;

    /** How many files a loss keeps — the photo of what broke, a complaint — and null on a movement that is not a loss. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?int $attachmentCount = null;

    /** The movement this one takes back, « Annuler ce mouvement »; null for any other. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $reversesMovementId = null;

    /** The movement that took this one back; null while none has. Said by the list, which reads it once for its page. */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public ?string $reversedById = null;

    /**
     * Whether « Annuler ce mouvement » is offered: a receipt, a loss or a move a person recorded, not taken back yet.
     * What stands on it since (a count, goods gone) is said when it is asked.
     */
    #[ApiProperty(writable: false)]
    #[Groups([self::READ])]
    public bool $reversible = false;

    /** The lot the write names, or none. */
    public function lot(): ?NamedLot
    {
        return null === $this->lotCode ? null : new NamedLot($this->lotCode, null === $this->lotExpiresOn ? null : new \DateTimeImmutable($this->lotExpiresOn));
    }

    public static function of(StockMovement $movement, bool $vendorAsRecorded = false): self
    {
        $resource = new self();
        $resource->id = $movement->getId()->toRfc4122();
        $resource->productId = $movement->getProduct()->getId()->toRfc4122();
        $resource->productReference = $movement->getProduct()->getReference();
        $resource->productName = $movement->getProduct()->getDetails()->name;
        $resource->unitCode = $movement->getProduct()->getUnit()->getCode();
        $resource->unitDecimals = $movement->getProduct()->getUnit()->getDecimals();
        $resource->locationId = $movement->getLocation()->getId()->toRfc4122();
        $resource->locationCode = $movement->getLocation()->getCode();
        $resource->locationName = $movement->getLocation()->getName();
        $resource->lotCode = $movement->getLot()?->getCode();
        $resource->lotExpiresOn = $movement->getLot()?->getExpiresOn()?->format('Y-m-d');
        $resource->kind = $movement->getKind()->value;
        $resource->quantity = $movement->getQuantity();
        $resource->sourceType = $movement->getSourceType();
        $resource->reason = $movement->getReason()?->value;
        $resource->note = $movement->getNote();
        $resource->vendorId = $movement->getVendor()?->getId()->toRfc4122();
        // Shown as the vendor kept when it was merged away, unless the company names the one recorded; the movement still
        // names the vendor the goods came from.
        $resource->vendorName = ($vendorAsRecorded ? $movement->getVendor() : $movement->getVendor()?->standingFor())?->getProfile()->name;
        $resource->supplierReference = $movement->getSupplierReference();
        $resource->receivedOn = $movement->getReceivedOn()?->format('Y-m-d');
        $resource->sourceId = $movement->getSourceId()?->toRfc4122();
        $resource->recordedBy = $movement->getRecordedBy()?->toRfc4122();
        $resource->at = $movement->getAt()->format(\DATE_ATOM);
        $resource->costTyped = $movement->isCostTyped();
        $resource->costToComplete = $movement->isCostToComplete();
        $resource->attachmentCount = StockMovement::SOURCE_LOSS === $movement->getSourceType() ? 0 : null;
        $resource->reversesMovementId = $movement->getReverses()?->getId()->toRfc4122();
        $resource->reversible = null === $movement->whyNotTakenBack();

        return $resource;
    }
}
