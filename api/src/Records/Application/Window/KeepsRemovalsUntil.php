<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application\Window;

use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * An undo still offered elsewhere that puts back rows naming a company's records, said by the context that offers it: a
 * record deleted meanwhile is named by nothing that stands, and that undo would meet it gone for good if the delete
 * became final first.
 */
#[AutoconfigureTag('app.record.removals_kept')]
interface KeepsRemovalsUntil
{
    /** The end of the longest undo it still offers in the company, none when it offers none. */
    public function until(Company $company): ?\DateTimeImmutable;
}
