<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Numbering;

use App\Tenancy\Domain\ValueObject\PrintedSequence;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Uid\Uuid;

/**
 * The numbers a context's documents carry, asked when a series' format is written: put back to a format it had before,
 * a series would go through numbers it already gave. Whoever numbers a document type from a series answers for it.
 */
#[AutoconfigureTag('app.numbering.given')]
interface NumbersGiven
{
    /** @return list<string> the document types of the series it answers for */
    public function documentTypes(): array;

    /** The highest sequence printed that way on the company's documents of that type, whichever series gave it; null for none. */
    public function highest(Uuid $companyId, string $documentType, PrintedSequence $printed): ?int;
}
