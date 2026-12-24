<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Numbering;

use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Tenancy\Application\Numbering\NumbersGiven;
use App\Tenancy\Domain\ValueObject\PrintedSequence;
use App\Tenancy\Infrastructure\Numbering\HighestSequence;
use Symfony\Component\Uid\Uuid;

/** The numbers the company's invoices and credit notes carry, for the format of their series. */
final readonly class InvoiceNumbersGiven implements NumbersGiven
{
    public function __construct(private HighestSequence $highest)
    {
    }

    public function documentTypes(): array
    {
        return [InvoiceType::Invoice->value, InvoiceType::CreditNote->value];
    }

    public function highest(Uuid $companyId, string $documentType, PrintedSequence $printed): ?int
    {
        return $this->highest->of('SELECT company_id, document_type, number FROM invoice', $companyId, $documentType, $printed);
    }
}
