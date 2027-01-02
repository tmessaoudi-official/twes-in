<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Domain\Model;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Model\Unit;
use App\Module\Invoices\Domain\ValueObject\Deduction;
use App\Module\Invoices\Domain\ValueObject\InvoiceLineDetails;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Service\LotCode;
use App\Shared\Domain\Service\CompanyOwned;
use App\Tenancy\Domain\Model\Company;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/** One line of an invoice or credit note (docs/SPEC.md § 4 invoice_line), written by its document and never on its own. */
#[ORM\Entity]
#[ORM\Table(name: 'invoice_line')]
#[ORM\Index(name: 'idx_invoice_line_invoice', columns: ['invoice_id'])]
#[ORM\Index(name: 'idx_invoice_line_company', columns: ['company_id'])]
#[ORM\Index(name: 'idx_invoice_line_product', columns: ['product_id'])]
#[ORM\Index(name: 'idx_invoice_line_unit', columns: ['unit_id'])]
#[ORM\Index(name: 'idx_invoice_line_source_delivery_note_line', columns: ['source_delivery_note_line_id'])]
#[ORM\Index(name: 'idx_invoice_line_deducts_invoice', columns: ['deducts_invoice_id'])]
#[ORM\Index(name: 'idx_invoice_line_credited_line', columns: ['credited_line_id'])]
#[ORM\Index(name: 'idx_invoice_line_left_with_line', columns: ['left_with_line_id'])]
class InvoiceLine implements CompanyOwned
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Invoice::class, inversedBy: 'lines')]
    #[ORM\JoinColumn(name: 'invoice_id', nullable: false, onDelete: 'CASCADE')]
    private Invoice $invoice;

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

    #[ORM\Column(type: Types::DECIMAL, precision: 6, scale: 3, nullable: true)]
    private ?string $discountRate;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    private ?string $discountAmount;

    /** The line after its own discount, as issuing fixed it; null on a draft, whose figures are worked out on every read. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    private ?string $lineNet = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    private ?string $lineTax = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    private ?string $lineGross = null;

    /**
     * What one unit of its product cost the company when the line was issued (docs/SPEC.md § 7, 2026-09-24 11:40,
     * RPT-01), read only with product.cost.read; null on a draft, for a line without a product or whose product has no
     * cost, and for a line in another unit than its product's, the only unit a cost is known in.
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $unitCost = null;

    /** The delivery note line it invoices; an id rather than an association, delivery notes being their own module. */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $sourceDeliveryNoteLineId;

    /** The lot or serial sold, for a product tracked by one: a direct invoice line takes its goods from it, and a credit note's returned line gives them back to it. */
    #[ORM\Column(length: LotCode::MAX, nullable: true)]
    private ?string $lotCode;

    /** On a credit note's line: whether its goods came back to stock. Nothing else reads it. */
    #[ORM\Column(options: ['default' => false])]
    private bool $returned;

    /** The title of the section of the document this line opens, which runs to the next titled line; null when it opens none. */
    #[ORM\Column(length: InvoiceLineDetails::SECTION_MAX, nullable: true)]
    private ?string $section;

    /**
     * On a credit note, the line of its invoice this line gives back, so what that line was discounted by is given back
     * in shares; an id rather than an association, as a credit note's lines are written again on every revision.
     */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $creditedLineId;

    /**
     * The line of an earlier invoice, credited since, its goods left with, whether or not this line still says they are
     * out; an id rather than an association, as a line is written again on every revision of its draft.
     */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $leftWithLineId;

    /** Whether the goods it bills were already out when it was drafted, so issuing it takes none of them out again. */
    #[ORM\Column(options: ['default' => false])]
    private bool $alreadyOut;

    /** How much of it was out already when it was issued, the rest having left with it; null on a draft, and where it does not say so. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    private ?string $alreadyOutQuantity = null;

    /** The deposit invoice this line gives back; null for any other line. */
    #[ORM\ManyToOne(targetEntity: Invoice::class)]
    #[ORM\JoinColumn(name: 'deducts_invoice_id', nullable: true)]
    private ?Invoice $deductsInvoice;

    /** @var Collection<int, InvoiceLineTax> */
    #[ORM\OneToMany(targetEntity: InvoiceLineTax::class, mappedBy: 'line', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => \SortDirection::Ascending])]
    private Collection $taxes;

    /** @internal a line is written by Invoice */
    public function __construct(Invoice $invoice, int $position, InvoiceLineDetails $details)
    {
        $this->id = Uuid::v7();
        $this->invoice = $invoice;
        $this->company = $invoice->getCompany();
        $this->position = $position;
        $this->product = $details->product;
        $this->description = $details->description;
        $this->quantity = $details->quantity;
        $this->unit = $details->unit;
        $this->unitPriceNet = $details->unitPriceNet;
        $this->discountRate = $details->discountRate;
        $this->discountAmount = $details->discountAmount;
        $this->sourceDeliveryNoteLineId = $details->sourceDeliveryNoteLineId;
        $this->lotCode = $details->lotCode;
        $this->returned = $details->returned;
        $this->section = $details->section;
        $this->creditedLineId = $details->creditedLineId;
        $this->leftWithLineId = $details->leftWithLineId;
        $this->alreadyOut = $details->alreadyOut;
        $this->deductsInvoice = $details->deduction?->deposit;
        $this->taxes = new ArrayCollection();
        foreach ($details->taxes as $index => $tax) {
            $this->taxes->add(new InvoiceLineTax($this, $index + 1, $tax, $details->deduction?->taxes[$tax->getCode()] ?? null));
        }
    }

    /**
     * @internal issuing writes what the line comes to, never recomputed afterwards
     *
     * @param array{net: string, tax: string, gross: string} $figures
     * @param self|null                                      $credited the invoice line a credit note's line gives back,
     *                                                                 whose frozen cost it takes back (credit_note.cost)
     */
    public function fix(array $figures, ?self $credited = null): void
    {
        $this->lineNet = $figures['net'];
        $this->lineTax = $figures['tax'];
        $this->lineGross = $figures['gross'];
        if (null !== $credited) {
            $this->unitCost = $credited->getUnitCost();

            return;
        }
        $product = $this->product;
        $this->unitCost = null !== $product && $product->getUnit()->getId()->equals($this->unit->getId()) ? $product->getDetails()->costPrice : null;
    }

    /** What one unit cost the company as it stood at issue; see the property for when it is null. */
    public function getUnitCost(): ?string
    {
        return $this->unitCost;
    }

    /** @return array{net: string, tax: string, gross: string}|null what issuing fixed; null on a draft */
    public function getFixedFigures(): ?array
    {
        if (null === $this->lineNet || null === $this->lineTax || null === $this->lineGross) {
            return null;
        }

        return ['net' => $this->lineNet, 'tax' => $this->lineTax, 'gross' => $this->lineGross];
    }

    /** @return array{string|null, string, string, string, string, string|null, list<string>, string|null, string|null, bool, array{string, array<string, string>}|null, string|null, string|null, string|null, string|null, bool} compared the way InvoiceLineDetails::values() is */
    public function values(): array
    {
        return [
            $this->product?->getId()->toRfc4122(),
            $this->description,
            $this->quantity,
            $this->unit->getId()->toRfc4122(),
            $this->unitPriceNet,
            $this->discountRate,
            \array_map(static fn (InvoiceLineTax $tax): string => $tax->getTaxComponent()->getId()->toRfc4122(), $this->getTaxes()),
            $this->sourceDeliveryNoteLineId?->toRfc4122(),
            $this->lotCode,
            $this->returned,
            $this->getDeduction()?->values(),
            $this->discountAmount,
            $this->section,
            $this->creditedLineId?->toRfc4122(),
            $this->leftWithLineId?->toRfc4122(),
            $this->alreadyOut,
        ];
    }

    /**
     * @internal a credit note's draft takes its share of the discount of the line it gives back, worked out from its
     * invoice and the credit notes already issued, in place of what was typed
     */
    public function giveBackDiscount(string $amount): void
    {
        $this->discountRate = null;
        $this->discountAmount = $amount;
    }

    /** On a credit note, the line of its invoice this line gives back; null for none. */
    public function getCreditedLineId(): ?Uuid
    {
        return $this->creditedLineId;
    }

    /** The line of an earlier invoice its goods left with; null for a line whose goods never left before it. */
    public function getLeftWithLineId(): ?Uuid
    {
        return $this->leftWithLineId;
    }

    /** Whether it says the goods it bills are already out. */
    public function isAlreadyOut(): bool
    {
        return $this->alreadyOut;
    }

    /** How much of it was out already when it was issued; null on a draft, and where it does not say so. */
    public function getAlreadyOutQuantity(): ?string
    {
        return $this->alreadyOutQuantity;
    }

    /** @internal issuing fixes how much of a line saying so was out already, never more than it bills */
    public function fixAlreadyOut(string $quantity): void
    {
        $this->alreadyOutQuantity = $this->alreadyOut ? Decimal::format(Decimal::of($quantity), InvoiceLineDetails::QUANTITY_DECIMALS) : null;
    }

    /** What of it leaves with its own invoice: all of it, less what was out already. */
    public function getQuantityLeaving(): string
    {
        return null === $this->alreadyOutQuantity ? $this->quantity : Decimal::format(Decimal::atLeastZero(Decimal::of($this->quantity)->sub(Decimal::of($this->alreadyOutQuantity))), InvoiceLineDetails::QUANTITY_DECIMALS);
    }

    /** The title of the section this line opens; null when it opens none. */
    public function getSection(): ?string
    {
        return $this->section;
    }

    /** What this line gives back of a deposit invoice; null for any other line. */
    public function getDeduction(): ?Deduction
    {
        if (null === $this->deductsInvoice) {
            return null;
        }
        $taxes = [];
        foreach ($this->getTaxes() as $tax) {
            $taxes[$tax->getTaxComponent()->getCode()] = $tax->getDeductedAmount() ?? throw new \LogicException('A line giving a deposit back states what it charged of each of its taxes.');
        }

        return new Deduction($this->deductsInvoice, $taxes);
    }

    /** Whether it bills goods, which a shelf holds, rather than a service, a line naming no product or a deposit given back. */
    public function billsGoods(): bool
    {
        return null === $this->deductsInvoice && true === $this->product?->isGoods();
    }

    /** Whether the goods of this line of a credit note came back to stock when it was issued. */
    public function isReturned(): bool
    {
        return $this->returned;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getInvoice(): Invoice
    {
        return $this->invoice;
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

    /** A percentage with three decimals; null for no discount. */
    public function getDiscountRate(): ?string
    {
        return $this->discountRate;
    }

    /** The line's whole discount as an amount, with three decimals; null for none, or one given as a rate. */
    public function getDiscountAmount(): ?string
    {
        return $this->discountAmount;
    }

    /** The delivery note line it invoices; null for a line written by hand. */
    public function getSourceDeliveryNoteLineId(): ?Uuid
    {
        return $this->sourceDeliveryNoteLineId;
    }

    /** The lot or serial sold; null when the line names none. */
    public function getLotCode(): ?string
    {
        return $this->lotCode;
    }

    /** @return list<InvoiceLineTax> in the order they are printed */
    public function getTaxes(): array
    {
        return array_values($this->taxes->toArray());
    }

    public function getCompany(): Company
    {
        return $this->company;
    }
}
