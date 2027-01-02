<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Export;

use App\ImportExport\Application\Export\AskedFile;
use App\ImportExport\Application\Export\DeclaresMadeFile;
use App\ImportExport\Application\Export\ExportQuery;
use App\ImportExport\Application\Export\ExportRefused;
use App\ImportExport\Application\Export\UnwritableExport;
use App\Module\Invoices\Application\Bulk\PrintInvoicesInBulk;
use App\Module\Invoices\Application\Print\NothingToPrint;
use App\Module\Invoices\Application\Print\PrintedInvoice;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\InvoicePermission;
use App\Module\Invoices\Infrastructure\Module\InvoicesModule;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * The invoices a person selected, as one PDF or as a zip of one PDF each, by their `id[]` in the order chosen, a list
 * page at most; `drafts=1` and `cancelled=1` take those too, under their watermark. Up to a hundred invoices leave the
 * company in one file, so, as for a list's export, it waits for a recent step-up and is recorded when fetched.
 */
final readonly class PrintedInvoiceSelection implements DeclaresMadeFile
{
    private const string PDF = 'pdf';
    private const string ZIP = 'zip';

    public function __construct(private PrintInvoicesInBulk $print)
    {
    }

    public function key(): string
    {
        return InvoiceExport::KEY;
    }

    public function permission(): string
    {
        return InvoicePermission::READ;
    }

    public function module(): string
    {
        return InvoicesModule::KEY;
    }

    public function formats(): array
    {
        return [self::PDF, self::ZIP];
    }

    public function mediaType(string $format): string
    {
        return self::ZIP === $format ? 'application/zip' : 'application/pdf';
    }

    public function readable(Company $company, ExportQuery $query): bool
    {
        return true;
    }

    public function asked(Company $company, ExportQuery $query, string $format): AskedFile
    {
        [$ids, $drafts, $cancelled] = self::selection($query);
        try {
            $this->print->refuseNothingToPrint($company, $ids, $drafts, $cancelled);
        } catch (InvalidInvoice|NothingToPrint $refused) {
            throw self::refused($refused);
        }

        return new AskedFile(InvoiceExport::KEY.'.'.$format, $query->parameters());
    }

    public function make(Company $company, ExportQuery $query, string $format, string $path, string $language): void
    {
        [$ids, $drafts, $cancelled] = self::selection($query);
        try {
            if (self::ZIP === $format) {
                self::zip($this->print->each($company, $ids, $drafts, $cancelled), $path);

                return;
            }
            if (false === @file_put_contents($path, $this->print->merged($company, $ids, $drafts, $cancelled))) {
                throw new UnwritableExport('The PDF could not be written.');
            }
        } catch (InvalidInvoice|NothingToPrint $refused) {
            throw self::refused($refused);
        }
    }

    public function audited(ExportQuery $query): array
    {
        return ['subject' => InvoiceExport::KEY, 'filters' => \array_map(\strval(...), array_keys($query->parameters()))];
    }

    /**
     * @return array{list<Uuid>, bool, bool}
     *
     * @throws ExportRefused
     */
    private static function selection(ExportQuery $query): array
    {
        $parameters = $query->parameters();
        $ids = [];
        foreach (\is_array($parameters['id'] ?? null) ? $parameters['id'] : (isset($parameters['id']) ? [$parameters['id']] : []) as $id) {
            if (!\is_string($id) || !Uuid::isValid($id)) {
                throw new ExportRefused('id', 'Each id[] is an invoice identifier.', 'invalid_value');
            }
            $ids[] = Uuid::fromString($id);
        }

        return [$ids, true === $query->flag('drafts'), true === $query->flag('cancelled')];
    }

    private static function refused(InvalidInvoice|NothingToPrint $refused): ExportRefused
    {
        if ($refused instanceof NothingToPrint) {
            return new ExportRefused(null, $refused->getMessage(), 'nothing_to_print', [], $refused);
        }

        // The selection is the address's `id[]`, which the bulk check names `ids`.
        return new ExportRefused('ids' === $refused->field ? 'id' : $refused->field, $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params, $refused);
    }

    /**
     * One PDF a file, each named as its own download is. Written to the path, since a zip has to be seekable.
     *
     * @param non-empty-list<PrintedInvoice> $printed
     */
    private static function zip(array $printed, string $path): void
    {
        $zip = new \ZipArchive();
        if (true !== $zip->open($path, \ZipArchive::OVERWRITE)) {
            throw new UnwritableExport('The zip could not be opened.');
        }
        $names = [];
        foreach ($printed as $invoice) {
            // Two series may share a number, as an invoice and a credit note of different establishments can.
            $name = $invoice->fileName;
            for ($copy = 2; isset($names[$name]); ++$copy) {
                $name = preg_replace('/\.pdf$/D', '', $invoice->fileName).'-'.$copy.'.pdf';
            }
            $names[$name] = true;
            $zip->addFromString($name, $invoice->contents);
        }
        // The archive is written as it closes: one the disk had no room for would be handed over cut short, or empty.
        if (!$zip->close()) {
            throw new UnwritableExport('The zip could not be written.');
        }
    }
}
