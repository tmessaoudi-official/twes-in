<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application\RemovedFiles;

use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * What a module says about the files its records keep: those taken off since a moment, each with the address its own
 * restore answers at, so « Récemment supprimés » lists them beside the deletes and puts them back through the record's
 * own rules. The file stays the owner's: the bin keeps no copy of it. Declared in the module's own `Infrastructure/Records/`.
 */
#[AutoconfigureTag('app.record.removed_files')]
interface DeclaresRemovedFiles
{
    /** What the screen names these files by, such as `expense_attachment`. */
    public function kind(): string;

    /** The permission putting one back asks, which the bin asks before showing it. */
    public function permission(): string;

    /** The module the records belong to; null for a core context. */
    public function module(): ?string;

    /** The name of the route putting one back, the record's own restore, which every file's `restorePath` is made from. */
    public function restoreRoute(): string;

    /**
     * The files taken off a record still there and still offered back at that moment: until the one each kept when it was
     * taken off, or $window after it where none was kept. A file whose record was deleted goes back with its record, never
     * on its own.
     *
     * @return list<RemovedFile>
     */
    public function stillUndoable(Company $company, \DateTimeImmutable $now, \DateInterval $window): array;
}
