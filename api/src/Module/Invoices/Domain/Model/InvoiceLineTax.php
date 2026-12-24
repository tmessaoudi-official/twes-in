<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Domain\Model;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\ValueObject\TaxFamily;
use App\Shared\Domain\Service\CompanyOwned;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A tax an invoice line carries, with the code, rate and VAT base behaviour the component had when the line was
 * written, taken again at issue: a company editing its tax later changes no issued invoice.
 */
#[ORM\Entity]
#[ORM\Table(name: 'invoice_line_tax')]
#[ORM\Index(name: 'idx_invoice_line_tax_line', columns: ['line_id'])]
#[ORM\Index(name: 'idx_invoice_line_tax_company', columns: ['company_id'])]
#[ORM\Index(name: 'idx_invoice_line_tax_component', columns: ['tax_component_id'])]
class InvoiceLineTax implements CompanyOwned
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: InvoiceLine::class, inversedBy: 'taxes')]
    #[ORM\JoinColumn(name: 'line_id', nullable: false, onDelete: 'CASCADE')]
    private InvoiceLine $line;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\Column]
    private int $position;

    #[ORM\ManyToOne(targetEntity: TaxComponent::class)]
    #[ORM\JoinColumn(name: 'tax_component_id', nullable: false)]
    private TaxComponent $taxComponent;

    #[ORM\Column(length: 32)]
    private string $code;

    #[ORM\Column(type: Types::DECIMAL, precision: 6, scale: 3)]
    private string $rate;

    #[ORM\Column]
    private bool $entersVatBase;

    /** On a line giving a deposit back, what the deposit charged of this tax; null on any other line. */
    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 3, nullable: true)]
    private ?string $deductedAmount;

    /** @internal a line's taxes are written by its line */
    public function __construct(InvoiceLine $line, int $position, TaxComponent $taxComponent, ?string $deductedAmount = null)
    {
        $this->id = Uuid::v7();
        $this->line = $line;
        $this->company = $line->getCompany();
        $this->position = $position;
        $this->taxComponent = $taxComponent;
        $this->deductedAmount = $deductedAmount;
        $this->retake();
    }

    public function getDeductedAmount(): ?string
    {
        return $this->deductedAmount;
    }

    /** @internal the code, rate and VAT base behaviour its component has now */
    public function retake(): void
    {
        $rate = $this->taxComponent->getRate() ?? throw new \LogicException(\sprintf('The line tax %s has no rate.', $this->taxComponent->getCode()));
        $this->code = $this->taxComponent->getCode();
        $this->rate = Decimal::format(Decimal::of($rate), 3);
        $this->entersVatBase = $this->taxComponent->entersVatBase();
    }

    /** @internal the code, rate and VAT base behaviour another line tax charged; with none, its component's now */
    public function retakeFrom(?self $charged): void
    {
        if (null === $charged) {
            $this->retake();

            return;
        }
        $this->code = $charged->code;
        $this->rate = $charged->rate;
        $this->entersVatBase = $charged->entersVatBase;
    }

    public function getLine(): InvoiceLine
    {
        return $this->line;
    }

    public function getTaxComponent(): TaxComponent
    {
        return $this->taxComponent;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    /** A percentage with three decimals. */
    public function getRate(): string
    {
        return $this->rate;
    }

    /** A VAT that charges nothing, which says neither why nor under which category: exempt, zero-rated or due elsewhere. */
    public function isVatAtZero(): bool
    {
        return TaxFamily::Vat === $this->taxComponent->getFamily() && 0 === Decimal::of($this->rate)->compare(0);
    }

    public function entersVatBase(): bool
    {
        return $this->entersVatBase;
    }
}
