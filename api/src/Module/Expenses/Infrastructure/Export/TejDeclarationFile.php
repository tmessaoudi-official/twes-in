<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Infrastructure\Export;

use App\ImportExport\Application\Export\AskedFile;
use App\ImportExport\Application\Export\DeclaresMadeFile;
use App\ImportExport\Application\Export\ExportForTheBooks;
use App\ImportExport\Application\Export\ExportQuery;
use App\ImportExport\Application\Export\ExportRefused;
use App\ImportExport\Application\Export\UnwritableExport;
use App\Module\Expenses\Application\Tej\DeclareTejWithholdings;
use App\Module\Expenses\Application\Tej\TejDeclaration;
use App\Module\Expenses\Application\Tej\TejDeclarationRefused;
use App\Module\Expenses\Infrastructure\ApiPlatform\Security\ExpensePermission;
use App\Module\Expenses\Infrastructure\Module\ExpensesModule;
use App\Module\Expenses\Infrastructure\Tej\TejDeclarationXml;
use App\Tenancy\Domain\Model\Company;

/**
 * The month's withholdings as the file the company uploads to Tunisia's TEJ platform (docs/research/
 * tax-data-tunisia.md § 2.2), `…/exports/tej.xml?month=YYYY-MM`, read with expense.read. It carries every vendor
 * withheld that month out at once, so it is an export, made by the import worker as every file is: what stops it is said
 * before a proof is asked, in the shape its dialog reads (the payments holding the month back), and again when it is
 * fetched, from the month as it stood when made. It goes to the tax authority's platform as it is, with no band to say
 * demo, so the demo hands none out.
 */
final readonly class TejDeclarationFile implements DeclaresMadeFile, ExportForTheBooks
{
    public const string KEY = 'tej';
    private const string XML = 'xml';

    public function __construct(private DeclareTejWithholdings $declare, private TejDeclarationXml $xml)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function permission(): string
    {
        return ExpensePermission::READ;
    }

    public function module(): string
    {
        return ExpensesModule::KEY;
    }

    public function formats(): array
    {
        return [self::XML];
    }

    public function mediaType(string $format): string
    {
        return 'application/xml; charset=UTF-8';
    }

    public function readable(Company $company, ExportQuery $query): bool
    {
        return true;
    }

    public function asked(Company $company, ExportQuery $query, string $format): AskedFile
    {
        return new AskedFile($this->declaration($company, $query)->fileName(), $query->parameters());
    }

    public function make(Company $company, ExportQuery $query, string $format, string $path, string $language): void
    {
        if (false === @file_put_contents($path, $this->xml->write($this->declaration($company, $query)))) {
            throw new UnwritableExport('The declaration could not be written.');
        }
    }

    public function audited(ExportQuery $query): array
    {
        // Recorded as every file handed out is, its filters by name: the month is the one it was asked for.
        return ['subject' => self::KEY, 'filters' => ['month']];
    }

    /** @throws ExportRefused */
    private function declaration(Company $company, ExportQuery $query): TejDeclaration
    {
        $month = $query->text('month') ?? '';
        if (1 !== preg_match('/^(20\d{2})-(0[1-9]|1[0-2])$/D', $month, $parts)) {
            throw new ExportRefused('month', 'A month is written YYYY-MM.', 'invalid_value');
        }
        try {
            return $this->declare->declare($company, (int) $parts[1], (int) $parts[2]);
        } catch (TejDeclarationRefused $refused) {
            throw new ExportRefused(null, $refused->getMessage(), $refused->reason, [], $refused, ['code' => $refused->reason, 'params' => (object) $refused->params, 'message' => $refused->getMessage(), 'expenses' => $refused->expenses]);
        }
    }
}
