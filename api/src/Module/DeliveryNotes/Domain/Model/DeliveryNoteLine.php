<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Domain\Model;

use App\Fiscal\Domain\Model\Unit;
use App\Module\DeliveryNotes\Domain\Exception\InvalidDeliveryNote;
use App\Module\DeliveryNotes\Domain\ValueObject\ChargedTax;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteLineDetails;
use App\Module\Products\Domain\Model\Product;
use App\Shared\Domain\Service\CompanyOwned;
use App\Tenancy\Domain\Model\Company;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/** One line of a delivery note (docs/SPEC.md § 4 delivery_note_line), written by its note and never on its own. */
#[ORM\Entity]
#[ORM\Table(name: 'delivery_note_line')]
#[ORM\Index(name: 'idx_delivery_note_line_note', columns: ['delivery_note_id'])]
#[ORM\Index(name: 'idx_delivery_note_line_company', columns: ['company_id'])]
#[ORM\Index(name: 'idx_delivery_note_line_product', columns: ['product_id'])]
#[ORM\Index(name: 'idx_delivery_note_line_unit', columns: ['unit_id'])]
#[ORM\Index(name: 'idx_delivery_note_line_source_quote_line', columns: ['source_quote_line_id'])]
#[ORM\Index(name: 'idx_delivery_note_line_source_invoice_line', columns: ['source_invoice_line_id'])]
class DeliveryNoteLine implements CompanyOwned
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: DeliveryNote::class, inversedBy: 'lines')]
    #[ORM\JoinColumn(name: 'delivery_note_id', nullable: false, onDelete: 'CASCADE')]
    private DeliveryNote $deliveryNote;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\Column]
    private int $position;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(name: 'product_id', nullable: true)]
    private ?Product $product;

    #[ORM\Column(type: Types::TEXT)]
    private string $description;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3)]
    private string $quantity;

    #[ORM\ManyToOne(targetEntity: Unit::class)]
    #[ORM\JoinColumn(name: 'unit_id', nullable: false)]
    private Unit $unit;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4)]
    private string $unitPriceNet;

    /**
     * What the quote line it delivers takes off it, as the note said it when it was validated or cancelled: the rate, or
     * this line's share of the amount. Null while a draft, whose share is worked out as it is read, and for a line whose
     * quote line gives none.
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 6, scale: 3, nullable: true)]
    private ?string $discountRate = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    private ?string $discountAmount = null;

    /** The lot or serial handed over (docs/SPEC.md § 7, 2026-09-24 12:40 row 5); null when the line names none. */
    #[ORM\Column(length: DeliveryNoteLineDetails::LOT_CODE_MAX, nullable: true)]
    private ?string $lotCode;

    /**
     * The line of the accepted quote it delivers; null for a line of the note's own. An id rather than an association:
     * quotes are their own module.
     */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $sourceQuoteLineId;

    /**
     * The line of the issued invoice whose goods it hands over; null otherwise. That invoice took the goods out of stock
     * and billed them, so this line moves no stock and is never invoiced. An id: invoices are their own module.
     */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $sourceInvoiceLineId;

    /** @var Collection<int, DeliveryNoteLineTax> */
    #[ORM\OneToMany(targetEntity: DeliveryNoteLineTax::class, mappedBy: 'line', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => \SortDirection::Ascending])]
    private Collection $taxes;

    /** @internal a line is written by DeliveryNote */
    public function __construct(DeliveryNote $deliveryNote, int $position, DeliveryNoteLineDetails $details)
    {
        $this->id = Uuid::v7();
        $this->deliveryNote = $deliveryNote;
        $this->company = $deliveryNote->getCompany();
        $this->position = $position;
        $this->product = $details->product;
        $this->description = $details->description;
        $this->quantity = $details->quantity;
        $this->unit = $details->unit;
        $this->unitPriceNet = $details->unitPriceNet;
        $this->lotCode = $details->lotCode;
        $this->sourceQuoteLineId = $details->sourceQuoteLineId;
        $this->sourceInvoiceLineId = $details->sourceInvoiceLineId;
        $this->taxes = new ArrayCollection();
        foreach ($details->taxes as $index => $tax) {
            $this->taxes->add(new DeliveryNoteLineTax($this, $index + 1, $tax, $details->charged[$tax->getId()->toRfc4122()] ?? null));
        }
    }

    /**
     * @internal validation checks the quantity against its unit as the unit counts today: a unit's decimals may have been
     * lowered since the line was written, and stock is moved in the unit's own precision
     *
     * @throws InvalidDeliveryNote
     */
    public function assertCountedByItsUnit(): void
    {
        [, $decimals] = [...explode('.', $this->quantity), ''];
        if (\strlen(rtrim($decimals, '0')) > $this->unit->getDecimals()) {
            throw new InvalidDeliveryNote('quantity', \sprintf('Line %d delivers %s, but the unit %s now counts with %d decimals: revise the line before validating.', $this->position, $this->quantity, $this->unit->getCode(), $this->unit->getDecimals()), 'quantity_decimals', ['unit' => $this->unit->getCode(), 'decimals' => $this->unit->getDecimals()]);
        }
    }

    /** @internal a discount kept is what the note said: it is never replaced */
    public function keepDiscount(?string $rate, ?string $amount): void
    {
        if (!$this->keepsDiscount()) {
            $this->discountRate = $rate;
            $this->discountAmount = $amount;
        }
    }

    public function keepsDiscount(): bool
    {
        return null !== $this->discountRate || null !== $this->discountAmount;
    }

    /** The rate it was validated with; null when it kept an amount or nothing. */
    public function getDiscountRate(): ?string
    {
        return $this->discountRate;
    }

    /** The share of its source line's amount it was validated with; null when it kept a rate or nothing. */
    public function getDiscountAmount(): ?string
    {
        return $this->discountAmount;
    }

    /**
     * @internal validation takes each tax's code, rate and VAT base behaviour again, as they stand on the issue day, but
     * on a line of an issued invoice, which says what that invoice charged
     */
    public function retakeTaxes(): void
    {
        if (null !== $this->sourceInvoiceLineId) {
            return;
        }
        foreach ($this->taxes as $tax) {
            $tax->retake();
        }
    }

    /**
     * @internal a line of an issued invoice says at its validation what that invoice charged, whatever the draft kept: one
     * saved by a release that kept the tax's own rate would print another tax than the one paid
     *
     * @param array<string, ChargedTax> $charged by the tax's id
     */
    public function chargeAsInvoiced(array $charged): void
    {
        foreach ($this->taxes as $tax) {
            $as = $charged[$tax->getTaxComponent()->getId()->toRfc4122()] ?? null;
            if (null !== $as) {
                $tax->charge($as);
            }
        }
    }

    /** @return array{string|null, string, string, string, string, list<string>, string|null, string|null, string|null} compared the way DeliveryNoteLineDetails::values() is */
    public function values(): array
    {
        return [
            $this->product?->getId()->toRfc4122(),
            $this->description,
            $this->quantity,
            $this->unit->getId()->toRfc4122(),
            $this->unitPriceNet,
            \array_map(static fn (DeliveryNoteLineTax $tax): string => $tax->getTaxComponent()->getId()->toRfc4122(), $this->getTaxes()),
            $this->lotCode,
            $this->sourceQuoteLineId?->toRfc4122(),
            $this->sourceInvoiceLineId?->toRfc4122(),
        ];
    }

    /** The line of the accepted quote it delivers; null for a line of the note's own. */
    public function getSourceQuoteLineId(): ?Uuid
    {
        return $this->sourceQuoteLineId;
    }

    /** The line of the issued invoice whose goods it hands over; null otherwise. */
    public function getSourceInvoiceLineId(): ?Uuid
    {
        return $this->sourceInvoiceLineId;
    }

    /** The lot or serial the line hands over; null when it names none. */
    public function getLotCode(): ?string
    {
        return $this->lotCode;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getDeliveryNote(): DeliveryNote
    {
        return $this->deliveryNote;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getProduct(): ?Product
    {
        return $this->product;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function getQuantity(): string
    {
        return $this->quantity;
    }

    public function getUnit(): Unit
    {
        return $this->unit;
    }

    public function getUnitPriceNet(): string
    {
        return $this->unitPriceNet;
    }

    /** @return list<DeliveryNoteLineTax> in the order they are printed */
    public function getTaxes(): array
    {
        return array_values($this->taxes->toArray());
    }

    public function getCompany(): Company
    {
        return $this->company;
    }
}
