<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Infrastructure\Numbering;

use App\Module\Quotes\Application\QuoteWorkflow;
use App\Tenancy\Application\Numbering\NumbersGiven;
use App\Tenancy\Domain\ValueObject\PrintedSequence;
use App\Tenancy\Infrastructure\Numbering\HighestSequence;
use Symfony\Component\Uid\Uuid;

/** The numbers the company's quotes carry, for the format of their series. */
final readonly class QuoteNumbersGiven implements NumbersGiven
{
    public function __construct(private HighestSequence $highest)
    {
    }

    public function documentTypes(): array
    {
        return [QuoteWorkflow::DOCUMENT_TYPE];
    }

    public function highest(Uuid $companyId, string $documentType, PrintedSequence $printed): ?int
    {
        return $this->highest->of(\sprintf("SELECT company_id, '%s' AS document_type, number FROM quote", QuoteWorkflow::DOCUMENT_TYPE), $companyId, $documentType, $printed);
    }
}
