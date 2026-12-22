<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Audit\Application;

use App\Tenancy\Domain\Model\Company;

/** The words the journal's screen says its entries in: an entry is stored by its codes, and nobody searches for those. */
interface JournalWords
{
    /** What the words typed are found in, as the screen of that language says it, the company's own wording included. */
    public function saying(Company $company, string $language, string $typed): SaidInJournal;
}
