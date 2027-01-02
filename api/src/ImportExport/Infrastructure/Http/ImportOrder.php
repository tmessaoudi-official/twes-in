<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Http;

use App\ImportExport\Application\DeclaresImport;
use App\ImportExport\Application\ImportMode;
use App\ImportExport\Application\ImportSubject;
use App\ImportExport\Application\Notation\DayOrder;
use App\ImportExport\Application\Notation\DecimalMark;
use App\ImportExport\Application\Notation\ImportNotation;
use App\Shared\Application\Spreadsheet\SpreadsheetFormat;
use App\Shared\Application\Spreadsheet\TextEncoding;
use App\Tenancy\Domain\Model\Company;

/**
 * A file sent to be imported or previewed and how to read it, as its request was checked: the person may import this
 * subject into this company, and every option is one the import offers. Run at once, or kept as a job's options for
 * the worker and read back from them.
 */
final readonly class ImportOrder
{
    /**
     * @param list<string>          $switches the switches ticked
     * @param array<string, string> $answers  the answer of each switch that is a choice
     * @param array<string, string> $pairing  the file's own headings by the column each is read as, '' for one ignored
     */
    public function __construct(
        public DeclaresImport $declaration,
        public ImportSubject $columns,
        public Company $company,
        public SpreadsheetFormat $format,
        public ?TextEncoding $encoding,
        public ImportNotation $notation,
        public ImportMode $mode,
        public bool $dryRun,
        public array $switches,
        public array $answers,
        public array $pairing,
        public string $contentHash,
    ) {
    }

    /**
     * What a job keeps of it to run it again in the worker; the subject and the company are the job's own.
     *
     * @return array<string, mixed>
     */
    public function options(): array
    {
        return [
            'format' => $this->format->value,
            'encoding' => $this->encoding?->value,
            'decimals' => $this->notation->decimals->value,
            'days' => $this->notation->days->value,
            'mode' => $this->mode->value,
            'dryRun' => $this->dryRun,
            'switches' => $this->switches,
            'answers' => $this->answers,
            'pairing' => $this->pairing,
        ];
    }

    /**
     * Read back from a job's options. What the request checked is not checked again; options that do not read back are
     * a job this release did not write, refused as such.
     *
     * @param array<string, mixed> $options
     */
    public static function ofOptions(DeclaresImport $declaration, ImportSubject $columns, Company $company, array $options, string $contentHash): self
    {
        $encoding = $options['encoding'] ?? null;
        $switches = $options['switches'] ?? null;
        $answers = $options['answers'] ?? null;
        $pairing = $options['pairing'] ?? null;
        if (!\is_array($switches) || !array_is_list($switches) || !\is_array($answers) || !\is_array($pairing) || !\is_bool($options['dryRun'] ?? null) || (null !== $encoding && !\is_string($encoding))) {
            throw new \UnexpectedValueException('An import job\'s options do not read back.');
        }

        return new self(
            $declaration,
            $columns,
            $company,
            SpreadsheetFormat::from(self::text($options, 'format')),
            null === $encoding ? null : TextEncoding::from($encoding),
            new ImportNotation(DecimalMark::from(self::text($options, 'decimals')), DayOrder::from(self::text($options, 'days'))),
            ImportMode::from(self::text($options, 'mode')),
            $options['dryRun'],
            \array_map(self::string(...), $switches),
            self::named($answers),
            self::named($pairing),
            $contentHash,
        );
    }

    /**
     * A map of words to words, as the request read it.
     *
     * @param array<mixed> $map
     *
     * @return array<string, string>
     */
    private static function named(array $map): array
    {
        $named = [];
        foreach ($map as $key => $value) {
            $named[(string) $key] = self::string($value);
        }

        return $named;
    }

    /** @param array<string, mixed> $options */
    private static function text(array $options, string $key): string
    {
        return self::string($options[$key] ?? null);
    }

    private static function string(mixed $value): string
    {
        if (!\is_string($value)) {
            throw new \UnexpectedValueException('An import job\'s options do not read back.');
        }

        return $value;
    }
}
