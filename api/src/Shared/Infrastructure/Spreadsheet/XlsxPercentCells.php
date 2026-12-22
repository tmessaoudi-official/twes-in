<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Spreadsheet;

use App\Shared\Application\Spreadsheet\UnreadableSpreadsheet;

/**
 * The cells of a workbook's first sheet that Excel shows as a percentage. Excel keeps « 5 % » as 0.05 and only the
 * cell's format multiplies it by a hundred; openspout reads that format but does not hand it over, so it is read here
 * from the workbook's own parts, and such a cell can be read as what it showed. The sheet is read beside openspout, a row
 * at a time and only as far as asked, so a file refused for its length is never read to its end here first.
 */
final class XlsxPercentCells
{
    /** Excel's own percentage formats, which a workbook names by number alone: « 0% » and « 0.00% ». */
    private const array BUILT_IN = [9, 10];

    /** A sheet's size, as Excel bounds it: 1,048,576 rows of 16,384 columns. */
    private const int LAST_LINE = 1_048_576;
    private const int COLUMNS = 16_384;

    /** The most cell formats Excel keeps in a workbook; each one a file lists is held while it is read. */
    private const int FORMATS = 65_490;

    /** The line of the row being read, null for one a reference puts outside any sheet; 0 before the first. */
    private ?int $line = 0;

    /** @var array{int, array<int, true>}|null the last row read: its line and its columns shown as a percentage */
    private ?array $row = null;

    /** @param array<int, true> $styles */
    private function __construct(private ?\XMLReader $sheet = null, private readonly array $styles = [])
    {
    }

    /**
     * @throws UnreadableSpreadsheet when the workbook lists more formats than Excel keeps
     */
    public static function of(string $path): self
    {
        $zip = new \ZipArchive();
        if (true !== $zip->open($path, \ZipArchive::RDONLY)) {
            return new self();
        }
        // A part this scan cannot read is left to openspout, which refuses the file in its own words.
        $quiet = libxml_use_internal_errors(true);
        try {
            $styles = self::percentStyles(self::part($zip, 'xl/styles.xml'), $path);
            $sheet = [] === $styles ? null : self::firstSheet(self::part($zip, 'xl/workbook.xml'), self::part($zip, 'xl/_rels/workbook.xml.rels'));
            $zip->close();

            $part = null === $sheet ? null : \XMLReader::fromUri('zip://'.$path.'#'.$sheet, null, \LIBXML_NONET);
            // Placed on its first row, as each reading leaves it on the next one.
            while (null !== $part && $part->read() && !self::startsARow($part)) {
                continue;
            }

            return new self($part, $styles);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($quiet);
        }
    }

    /**
     * The columns (from 0) of a line whose number is shown as a percentage. Lines are asked for in their order, as
     * openspout hands them over: a row named again, or out of its turn, is one openspout passes over too.
     *
     * @return array<int, true>
     */
    public function on(int $line): array
    {
        while (null !== $this->sheet && (null === $this->row || $this->row[0] < $line)) {
            $this->readRow($this->sheet);
        }

        return null !== $this->row && $this->row[0] === $line ? $this->row[1] : [];
    }

    /**
     * A part's bytes, or none when the zip cannot give them whole: a damaged part makes the zip library warn
     * (« CRC error », « Premature end of file ») and is left to openspout, which refuses the file in its own words.
     */
    private static function part(\ZipArchive $zip, string $name): string
    {
        $damaged = false;
        set_error_handler(static function () use (&$damaged): bool {
            $damaged = true;

            return true;
        });
        try {
            $bytes = $zip->getFromName($name);
        } finally {
            restore_error_handler();
        }

        return $damaged || false === $bytes ? '' : $bytes;
    }

    /**
     * A percent sign in quotes, escaped or in brackets is written out as it is, without multiplying: « 0"%" » shows 5
     * as « 5% ».
     */
    public static function showsAPercentage(string $code): bool
    {
        return str_contains((string) preg_replace('/"[^"]*"|\\\\.|\[[^\]]*\]/', '', $code), '%');
    }

    /**
     * @return array<int, true> the indexes of `cellXfs`, which a cell's `s` names, whose number format is a percentage
     *
     * @throws UnreadableSpreadsheet
     */
    private static function percentStyles(string $xml, string $path): array
    {
        if ('' === $xml) {
            return [];
        }
        $reader = \XMLReader::fromString($xml, null, \LIBXML_NONET);
        /** @var array<int, bool> $formats each number format the workbook defines, and whether it is a percentage */
        $formats = [];
        $styles = [];
        $inCellFormats = false;
        $index = 0;
        while ($reader->read()) {
            if (\XMLReader::END_ELEMENT === $reader->nodeType && 'cellXfs' === $reader->localName) {
                $inCellFormats = false;
            }
            if (\XMLReader::ELEMENT !== $reader->nodeType) {
                continue;
            }
            if ('numFmt' === $reader->localName) {
                $formats[(int) $reader->getAttribute('numFmtId')] = self::showsAPercentage((string) $reader->getAttribute('formatCode'));
            } elseif ('cellXfs' === $reader->localName) {
                $inCellFormats = !$reader->isEmptyElement;
            } elseif ($inCellFormats && 'xf' === $reader->localName) {
                $format = (int) $reader->getAttribute('numFmtId');
                if (\in_array($format, self::BUILT_IN, true) || ($formats[$format] ?? false)) {
                    $styles[$index] = true;
                }
                ++$index;
            }
            if (max($index, \count($formats)) > self::FORMATS) {
                throw new UnreadableSpreadsheet(\sprintf('"%s" lists more than %d cell formats.', basename($path), self::FORMATS));
            }
        }
        $reader->close();

        return $styles;
    }

    /** The first sheet's part, the one an import reads, as its relationship names it. */
    private static function firstSheet(string $workbook, string $relationships): ?string
    {
        if ('' === $workbook || '' === $relationships) {
            return null;
        }
        $reader = \XMLReader::fromString($workbook, null, \LIBXML_NONET);
        $id = null;
        while (null === $id && $reader->read()) {
            if (\XMLReader::ELEMENT === $reader->nodeType && 'sheet' === $reader->localName) {
                $id = $reader->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            }
        }
        $reader->close();
        if (null === $id) {
            return null;
        }

        $reader = \XMLReader::fromString($relationships, null, \LIBXML_NONET);
        $target = null;
        while (null === $target && $reader->read()) {
            if (\XMLReader::ELEMENT === $reader->nodeType && 'Relationship' === $reader->localName && $id === $reader->getAttribute('Id')) {
                $target = $reader->getAttribute('Target');
            }
        }
        $reader->close();

        // « worksheets/sheet1.xml » beside the workbook, or « /xl/worksheets/sheet1.xml » from the archive's root.
        return null === $target ? null : (str_starts_with($target, '/') ? substr($target, 1) : 'xl/'.$target);
    }

    /**
     * Reads one row, up to the next one's start: a line or a cell without its reference follows the one before it.
     */
    private function readRow(\XMLReader $sheet): void
    {
        $quiet = libxml_use_internal_errors(true);
        try {
            if (!self::startsARow($sheet)) {
                $sheet->close();
                $this->sheet = null;
                $this->row = null;

                return;
            }
            // A line or a column a reference puts outside any sheet is null: nothing after it on its row is marked, and
            // no arithmetic runs on a number the file chose.
            $reference = $sheet->getAttribute('r');
            $this->line = null === $reference ? (null === $this->line ? null : $this->line + 1) : self::lineOf($reference);
            $column = -1;
            $marked = [];
            while ($sheet->read() && !self::startsARow($sheet)) {
                if (\XMLReader::ELEMENT !== $sheet->nodeType || 'c' !== $sheet->localName) {
                    continue;
                }
                $reference = $sheet->getAttribute('r');
                $column = null === $reference ? (null === $column ? null : $column + 1) : self::columnOf($reference);
                $style = $sheet->getAttribute('s');
                if (null !== $column && $column < self::COLUMNS && null !== $style && isset($this->styles[(int) $style])) {
                    $marked[$column] = true;
                }
            }
            $this->row = null === $this->line || $this->line > self::LAST_LINE ? null : [$this->line, $marked];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($quiet);
        }
    }

    private static function startsARow(\XMLReader $sheet): bool
    {
        return \XMLReader::ELEMENT === $sheet->nodeType && 'row' === $sheet->localName;
    }

    /** « A1 » is column 0, « AB7 » column 27; null for more letters than a sheet's last column, « XFD », has. */
    private static function columnOf(string $reference): ?int
    {
        $letters = (string) preg_replace('/[^A-Z]/', '', strtoupper($reference));
        if ('' === $letters || \strlen($letters) > 3) {
            return null;
        }
        $column = 0;
        foreach (str_split($letters) as $letter) {
            $column = $column * 26 + \ord($letter) - 64;
        }

        return $column - 1;
    }

    /** A row's number as its reference writes it; null for one no sheet has. */
    private static function lineOf(string $reference): ?int
    {
        return 1 === preg_match('/^[1-9]\d{0,6}$/D', $reference) && (int) $reference <= self::LAST_LINE ? (int) $reference : null;
    }
}
