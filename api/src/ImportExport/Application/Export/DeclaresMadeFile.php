<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Export;

use App\Shared\Application\PdfRenderingFailed;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A module says what file of its own the import worker makes beside the lists' own (`DeclaresExport`), since making
 * it grows with what it reads: a selection printed as one PDF or a zip of PDFs. Asked for by a POST that answers the
 * job and the address the file is fetched from once made, as a list's file is; collected into `MadeFiles`.
 */
#[AutoconfigureTag('app.export.made')]
interface DeclaresMadeFile
{
    /** The job's subject, as the address names it: `invoices`. */
    public function key(): string;

    /** The permission that reads on screen what the file holds. */
    public function permission(): string;

    /** The key of the module what it holds belongs to: switched off, nothing of it is made either. */
    public function module(): ?string;

    /** @return non-empty-list<string> the formats it comes in, as the address names them */
    public function formats(): array;

    /** What a file of that format is served as. */
    public function mediaType(string $format): string;

    /**
     * Refuses at once, read only, what it cannot be made of, and names the file: what stops it is said before a proof
     * is asked.
     *
     * @throws ExportRefused
     */
    public function asked(Company $company, ExportQuery $query, string $format): string;

    /**
     * Makes the file from what it reads as it stands now, to `$path`, which the caller removes.
     *
     * @throws ExportRefused      when what it reads now cannot be made into it
     * @throws PdfRenderingFailed when the renderer did not render
     * @throws UnwritableExport   when the file could not be written
     */
    public function make(Company $company, ExportQuery $query, string $format, string $path): void;

    /**
     * What the journal records of a file handed out: its subject and the names of the parameters it was made under.
     *
     * @return array{subject: string, filters: list<string>}
     */
    public function audited(ExportQuery $query): array;
}
