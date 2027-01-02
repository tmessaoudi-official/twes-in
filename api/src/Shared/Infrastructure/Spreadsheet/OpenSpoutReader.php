<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Spreadsheet;

use App\Shared\Application\Spreadsheet\SpreadsheetFormat;
use App\Shared\Application\Spreadsheet\SpreadsheetReader;
use App\Shared\Application\Spreadsheet\TextEncoding;
use App\Shared\Application\Spreadsheet\UnreadableSpreadsheet;
use App\Shared\Infrastructure\Storage\ScratchFiles;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\OpenSpoutException;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The spreadsheet port on openspout, the one file in this codebase that names it. It streams: a row is read, handed
 * over and forgotten, so the memory a 50 000-row import takes does not depend on how long the file is.
 */
final class OpenSpoutReader implements SpreadsheetReader
{
    /** How much of a part the document type scan reads at a time. */
    public const int SCAN_CHUNK = 65536;

    /** « DOCTYPE » in EBCDIC, the same in every one of its code pages (the « <! » before it is not). */
    private const string EBCDIC_DOCTYPE = "\xC4\xD6\xC3\xE3\xE8\xD7\xC5";

    /** « <?xm » in EBCDIC, by which libxml2 knows a part written so before it reads what encoding it names. */
    private const string EBCDIC_XML = "\x4C\x6F\xA7\x94";

    /** The encodings a part may name: those that write « <!DOCTYPE » in its own ASCII bytes, NUL bytes aside. */
    private const string PLAIN_ENCODING = '/^(?:utf-8|utf-16(?:le|be)?|us-ascii|ascii|iso-8859-\d{1,2}|windows-125\d)$/iD';

    /**
     * @param int    $maxInflatedBytes what a workbook's parts may inflate to, together: a few kilobytes of zip can hold gigabytes
     * @param string $copies           where a CSV in another encoding is written out in UTF-8 while it is read; empty for
     *                                 the system's temporary directory
     */
    public function __construct(
        #[Autowire(param: 'app.import.max_inflated_bytes')] private readonly int $maxInflatedBytes,
        private readonly ScratchFiles $scratch,
        private readonly string $copies = '',
    ) {
    }

    public function encodingOf(string $path, SpreadsheetFormat $format): ?TextEncoding
    {
        return SpreadsheetFormat::Csv === $format ? CsvSniffer::encodingOf($path) : null;
    }

    /**
     * Excel keeps a number as a float and a date as a number of days. Both are converted here rather than downstream,
     * so that every importer parses text and only text.
     */
    public function rows(string $path, SpreadsheetFormat $format, ?TextEncoding $encoding = null): iterable
    {
        if (SpreadsheetFormat::Csv !== $format || TextEncoding::Utf8 === ($encoding ??= CsvSniffer::encodingOf($path))) {
            yield from $this->read($path, $format);

            return;
        }

        // A copy that could not be made is the server's disk, never the person's file.
        $copy = $this->scratch->path('twes-csv-', $this->copies);
        // Removed however the reading ends: finished, refused, or left halfway by a caller that stopped asking.
        try {
            CsvTranscoder::toUtf8($path, $copy, $encoding);
            yield from $this->read($copy, $format);
        } finally {
            unlink($copy);
        }
    }

    /**
     * @return iterable<int, list<string>>
     *
     * @throws UnreadableSpreadsheet
     */
    private function read(string $path, SpreadsheetFormat $format): iterable
    {
        $reader = match ($format) {
            SpreadsheetFormat::Csv => new CsvReader(CsvSniffer::optionsFor($path)),
            // Dates stay dates rather than being formatted by the cell's own format, which is the author's locale
            // and not a contract; empty rows stay so that a row keeps the line number its author sees.
            SpreadsheetFormat::Xlsx => new XlsxReader(new XlsxOptions(SHOULD_FORMAT_DATES: false, SHOULD_PRESERVE_EMPTY_ROWS: true)),
        };

        if (SpreadsheetFormat::Xlsx === $format) {
            $this->refuseWhatInflatesTooFar($path);
            $this->refuseDeclaredDocumentTypes($path);
            XlsxSheetBounds::refuseWiderThanASheet($path);
        }

        try {
            $reader->open($path);
        } catch (\Throwable $failure) {
            throw new UnreadableSpreadsheet(\sprintf('"%s" could not be read as %s.', basename($path), $format->value), previous: $failure);
        }

        try {
            // Read beside openspout, which knows a cell's format but keeps it: what Excel shows as 5 % it holds as 0.05.
            $percentages = SpreadsheetFormat::Xlsx === $format ? XlsxPercentCells::of($path) : null;
            foreach (self::firstSheetRows($reader, $path, $format) as $number => $row) {
                $cells = [];
                $shown = $percentages?->on($number) ?? [];
                foreach (array_values($row->cells) as $column => $cell) {
                    $value = $cell instanceof FormulaCell ? $cell->getComputedValue() : $cell->getValue();
                    $cells[] = isset($shown[$column]) ? self::percentage($value) : self::text($value);
                }

                yield $number => SpreadsheetFormat::Csv === $format ? \array_map(CsvFormula::restored(...), $cells) : $cells;
            }
        } finally {
            $reader->close();
        }
    }

    /**
     * The first sheet's rows as openspout reads them, a malformed file refused as unreadable whichever way openspout
     * fails on it: its own exceptions, and the errors of a part it did not expect to be missing or broken (a shared
     * string read before any shared strings part, an XML node of another kind than it asserts). Only openspout runs
     * in here, so an error of this class's own conversions is never taken for a file's fault.
     *
     * @return \Generator<int, Row>
     *
     * @throws UnreadableSpreadsheet
     */
    private static function firstSheetRows(CsvReader|XlsxReader $reader, string $path, SpreadsheetFormat $format): \Generator
    {
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $number => $row) {
                    // openspout keys a row by its line in the file; asserted rather than assumed, because that key
                    // is what every rejected row's reason will name.
                    \assert(\is_int($number));

                    yield $number => $row;
                }

                // A template has one sheet, and a person's own file is asked to put its data in the first.
                break;
            }
        } catch (OpenSpoutException|\Error $failure) {
            throw new UnreadableSpreadsheet(\sprintf('"%s" could not be read as %s.', basename($path), $format->value), previous: $failure);
        }
    }

    /**
     * Read from the zip's own directory, before anything is inflated. The directory is what the file says of itself: one
     * that understates a part is caught by `refuseDeclaredDocumentTypes`, which counts what it reads, since the zip
     * library hands such a part over whole.
     *
     * @throws UnreadableSpreadsheet
     */
    private function refuseWhatInflatesTooFar(string $path): void
    {
        $zip = new \ZipArchive();
        if (true !== $zip->open($path, \ZipArchive::RDONLY)) {
            // Not a zip at all: the reader says so in its own words.
            return;
        }
        try {
            $inflated = 0;
            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $inflated += (int) ($zip->statIndex($index)['size'] ?? 0);
                if ($inflated > $this->maxInflatedBytes) {
                    throw $this->inflatesTooFar($path);
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * No workbook a spreadsheet application writes declares a document type, and libxml2, which openspout,
     * `XlsxSheetBounds` and `XlsxPercentCells` parse with, has had its flaws in handling one (CVE-2026-6653, unfixed in the image's Debian): a
     * workbook any of whose parts declares one is refused before anything parses it. Every part is read, whatever its
     * name, since a relationship may name a sheet anything. Read a piece at a time, the end of each piece carried into
     * the next, with NUL bytes dropped so that a part in UTF-16 or UTF-32 reads as ASCII would; EBCDIC, which libxml2
     * also recognises, is looked for by its own bytes. A part naming an encoding that writes ASCII otherwise (UTF-7) is
     * refused, as this search would not see a declaration in it. The bytes read are counted, so nothing past the limit
     * is inflated here, nor by the readers after it.
     *
     * @throws UnreadableSpreadsheet
     */
    private function refuseDeclaredDocumentTypes(string $path): void
    {
        $zip = new \ZipArchive();
        if (true !== $zip->open($path, \ZipArchive::RDONLY)) {
            // Not a zip at all: the reader says so in its own words.
            return;
        }
        try {
            $left = $this->maxInflatedBytes;
            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $part = $zip->getStreamIndex($index);
                if (false === $part) {
                    // A part that cannot be read cannot be vouched for.
                    throw new UnreadableSpreadsheet(\sprintf('"%s" has a part that cannot be read.', basename($path)));
                }
                try {
                    $left = $this->refuseADeclarationIn($part, $path, $left);
                } finally {
                    fclose($part);
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @param resource $part
     *
     * @return int how many bytes the parts after this one may still inflate to
     *
     * @throws UnreadableSpreadsheet
     */
    private function refuseADeclarationIn($part, string $path, int $left): int
    {
        $carried = null;
        while (true) {
            // A part whose compressed bytes are damaged makes the zip stream warn (« Zlib error: data error ») and
            // hand over what it could: refused as unreadable, rather than scanned short or turned into an error. A
            // wrong checksum (« CRC error ») is said only when asked for more than the part holds, hence the read
            // past its end, which feof() alone would spare.
            $damaged = false;
            set_error_handler(static function () use (&$damaged): bool {
                $damaged = true;

                return true;
            });
            try {
                $piece = fread($part, self::SCAN_CHUNK);
            } finally {
                restore_error_handler();
            }
            if (false === $piece || $damaged) {
                throw new UnreadableSpreadsheet(\sprintf('"%s" has a part that cannot be read.', basename($path)));
            }
            if ('' === $piece && feof($part)) {
                return $left;
            }
            $left -= \strlen($piece);
            if ($left < 0) {
                throw $this->inflatesTooFar($path);
            }
            $text = ($carried ?? '').str_replace("\0", '', $piece);
            if (false !== stripos($text, '<!DOCTYPE') || str_contains($text, self::EBCDIC_DOCTYPE)) {
                throw new UnreadableSpreadsheet(\sprintf('"%s" declares a document type.', basename($path)), reason: UnreadableSpreadsheet::DOCUMENT_TYPE);
            }
            if (null === $carried && !self::readsAsAscii($text)) {
                throw new UnreadableSpreadsheet(\sprintf('"%s" has a part in an encoding no spreadsheet application writes.', basename($path)));
            }
            // The longer needle less one byte: a declaration cut between two pieces is found whole in the next.
            $carried = substr($text, -(\strlen('<!DOCTYPE') - 1));
        }
    }

    /**
     * Whether a part starting so writes its markup in ASCII's own bytes, NUL bytes aside, and nothing it could hold is
     * hidden from the search above. An XML declaration not closed in the first piece hides what it names: refused too.
     */
    private static function readsAsAscii(string $start): bool
    {
        if (str_starts_with($start, self::EBCDIC_XML)) {
            return false;
        }
        $start = preg_replace('/^(?:\xEF\xBB\xBF|\xFF\xFE|\xFE\xFF)/', '', $start) ?? '';
        if (!str_starts_with($start, '<?xml')) {
            return true;
        }
        $end = strpos($start, '?>');
        if (false === $end) {
            return false;
        }
        preg_match_all('/encoding\s*=\s*["\']([^"\']*)["\']/', substr($start, 0, $end), $named);

        return array_all($named[1], static fn (string $encoding): bool => 1 === preg_match(self::PLAIN_ENCODING, $encoding));
    }

    private function inflatesTooFar(string $path): UnreadableSpreadsheet
    {
        return new UnreadableSpreadsheet(\sprintf('"%s" inflates to more than %d bytes.', basename($path), $this->maxInflatedBytes));
    }

    /** A number shown as a percentage, read as it showed: 0.05 is « 5% ». */
    private static function percentage(mixed $value): string
    {
        if (!\is_int($value) && !\is_float($value)) {
            return self::text($value);
        }

        // float: Excel keeps the percentage as a float; ten decimals hold any a column takes, and round its noise away.
        return rtrim(rtrim(number_format($value * 100, 10, '.', ''), '0'), '.').'%';
    }

    /**
     * What a cell becomes as text. A computed cell is the value its spreadsheet last worked out, which is what the person
     * saw; one no spreadsheet ever computed has none, and reads blank.
     *
     * A float is written by `json_encode` rather than cast: PHP's `precision` of 14 turns 123456789012345.67 into
     * "1.2345678901235E+14", losing a digit and producing a notation no parser downstream reads, while
     * `serialize_precision` gives back the shortest text that is still the same number. An int is already exact.
     */
    private static function text(mixed $value): string
    {
        return match (true) {
            null === $value => '',
            \is_bool($value) => $value ? '1' : '0',
            \is_float($value) => json_encode($value, \JSON_PRESERVE_ZERO_FRACTION) ?: '',
            \is_int($value) => (string) $value,
            \is_string($value) => $value,
            $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
            $value instanceof \DateInterval => $value->format('%H:%I:%S'),
            // Every kind of cell openspout reads is covered above — rich text comes back as a string, and an error
            // cell holds one. The arm is here so a kind added later arrives empty rather than as a cast of an object.
            default => '',
        };
    }
}
