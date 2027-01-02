<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure;

use App\Shared\Application\Spreadsheet\SpreadsheetFormat;
use App\Shared\Application\Spreadsheet\TextEncoding;
use App\Shared\Application\Spreadsheet\UnreadableSpreadsheet;
use App\Shared\Application\Spreadsheet\UnwritableSpreadsheet;
use App\Shared\Application\Storage\StorageFull;
use App\Shared\Infrastructure\Spreadsheet\CsvSniffer;
use App\Shared\Infrastructure\Spreadsheet\CsvTranscoder;
use App\Shared\Infrastructure\Spreadsheet\OpenSpoutReader;
use App\Shared\Infrastructure\Spreadsheet\OpenSpoutWriter;
use App\Shared\Infrastructure\Storage\ScratchFiles;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The spreadsheet port's one adapter (docs/SPEC.md § 7, import and export). What a row of a file becomes is the whole
 * contract every importer downstream is built on, so the cases below are about fidelity rather than about openspout:
 * what a number, a date and an empty row turn into, and that a row keeps the number it has in the file.
 */
#[CoversClass(OpenSpoutReader::class)]
#[CoversClass(CsvTranscoder::class)]
#[CoversClass(CsvSniffer::class)]
#[CoversClass(OpenSpoutWriter::class)]
final class SpreadsheetTest extends TestCase
{
    private const int MAX_INFLATED_BYTES = 1024 * 1024;

    /** @var list<string> */
    private array $written = [];

    protected function tearDown(): void
    {
        foreach ($this->written as $path) {
            @unlink($path);
        }
        $this->written = [];
    }

    /** @return iterable<string, array{SpreadsheetFormat}> */
    public static function formats(): iterable
    {
        yield 'csv' => [SpreadsheetFormat::Csv];
        yield 'xlsx' => [SpreadsheetFormat::Xlsx];
    }

    #[DataProvider('formats')]
    public function testARoundTripKeepsEveryCellAsItWasWritten(SpreadsheetFormat $format): void
    {
        $rows = [
            ['reference', 'name', 'price'],
            ['ART-001', 'Portable 14"', '1299.00'],
            ['ART-002', 'Écran 27" — 4K', '399.90'],
        ];

        self::assertSame($rows, array_values(iterator_to_array($this->roundTrip($rows, $format))));
    }

    /**
     * Audit 2026-10-06, D-2: a CSV cell opened in a spreadsheet that begins like a formula is run as one, which is how a
     * customer's name such as `=HYPERLINK(...)` or `-2+3+cmd|...` reaches whoever opens the export. In the file such a
     * cell starts with a quote, which a spreadsheet shows as text; a plain negative amount is a number and stays as it is.
     */
    public function testACsvCellThatASpreadsheetWouldRunAsAFormulaIsWrittenAsText(): void
    {
        $path = $this->path('csv');
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Csv, [[
            '=HYPERLINK("http://x","y")', '+216 22 333 444', '@SUM(A1)', '-2+3+cmd', "\t=1", "\r=1", '-12.500', '-7', 'ART-001',
        ]]);

        $written = (string) file_get_contents($path);
        foreach (['\'=HYPERLINK', '\'+216', '\'@SUM', '\'-2+3', "'\t=1", "'\r=1"] as $quoted) {
            self::assertStringContainsString($quoted, $written, $quoted);
        }
        self::assertStringNotContainsString("'-12.500", $written, 'a negative amount is a number');
        self::assertStringNotContainsString("'-7", $written);
        self::assertStringNotContainsString("'ART", $written);
    }

    public function testACsvCellQuotedAgainstFormulasReadsBackAsItWasWritten(): void
    {
        $rows = [['=1+1', '+216 22 333 444', '@x', '-2+3', '-12.500', "'quoted by its author"]];

        self::assertSame($rows, array_values(iterator_to_array($this->roundTrip($rows, SpreadsheetFormat::Csv))));
    }

    /**
     * A row's key is its line in the file, so a reason can name it. openspout drops empty rows by default, which would
     * silently renumber every row below one — the reason "line 7" would then point at line 6.
     */
    #[DataProvider('formats')]
    public function testAnEmptyRowKeepsTheNumbersOfTheRowsBelowIt(SpreadsheetFormat $format): void
    {
        $read = $this->roundTrip([['reference'], ['ART-001'], [''], ['ART-002']], $format);

        self::assertSame('ART-002', iterator_to_array($read)[4][0] ?? null);
    }

    /**
     * Excel hands a big number back as a float, and PHP's `precision` of 14 then casts it to `1.2345678901235E+14`:
     * a lost digit and a notation no importer parses. Money and long references both land in this case.
     *
     * The fixture is built through openspout itself rather than through our own writer, which takes strings: written as
     * a string this would be read back as a string whatever the conversion did, and the case would pass while proving
     * nothing. A number has to reach the file as a number for the reader to be the thing under test.
     */
    public function testALongNumberSurvivesAsItsDigitsRatherThanAsScientificNotation(): void
    {
        $path = $this->typed([[123456789012345, 123456789012345.67, 19.99]]);

        self::assertSame(
            ['123456789012345', '123456789012345.67', '19.99'],
            iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx))[1],
        );
    }

    /**
     * A cell Excel computes holds its formula and the value Excel last worked out, which is what the person saw: a price
     * written « =A1*1.19 » is that price, never the formula's text.
     */
    public function testAComputedCellIsReadAsTheValueItShowed(): void
    {
        $path = $this->typed([[12.5, '=A1*1.19']]);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        self::assertStringContainsString('<f>A1*1.19</f>', $sheet, 'the fixture holds the formula');
        // What Excel stores beside a formula: the value it computed, here with a binary float's noise.
        $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('<f>A1*1.19</f>', '<f>A1*1.19</f><v>14.875000000000002</v>', $sheet));
        $zip->close();

        self::assertSame(['12.5', '14.875000000000002'], iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx))[1]);
    }

    /**
     * Excel keeps « 5 % » as 0.05 and shows it a hundred times larger through the cell's format: read as 0.05, a
     * discount of 5 % would be imported as one of 0.05 %. Such a cell is read as what it showed, sign included, for the
     * column to refuse it; a percent sign written out in quotes multiplies nothing, and a text keeps its words.
     *
     * @param \Closure(string): string $rewrite what another spreadsheet writes differently from openspout
     */
    #[DataProvider('workbookShapes')]
    public function testACellShownAsAPercentageIsReadAsItShowed(\Closure $rewrite): void
    {
        $path = $this->path('xlsx');
        $writer = new XlsxWriter();
        $writer->openToFile($path);
        $writer->addRow(new Row([
            Cell::fromValue(0.05, (new Style())->withFormat('0%')),
            Cell::fromValue(0.075, (new Style())->withFormat('0.00%')),
            Cell::fromValue(0.125, (new Style())->withFormat('0.0%')),
            Cell::fromValue(5, (new Style())->withFormat('0"%"')),
            Cell::fromValue(0.05, (new Style())->withFormat('0.00')),
            Cell::fromValue('cinq', (new Style())->withFormat('0%')),
            Cell::fromValue(1, (new Style())->withFormat('0%')),
        ]));
        $writer->addRow(new Row([Cell::fromValue(0.05), Cell::fromValue(0.05, (new Style())->withFormat('0%'))]));
        $writer->close();
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        foreach (['xl/worksheets/sheet1.xml', 'xl/_rels/workbook.xml.rels'] as $part) {
            $zip->addFromString($part, $rewrite((string) $zip->getFromName($part)));
        }
        $zip->close();

        self::assertSame(
            [1 => ['5%', '7.5%', '12.5%', '5', '0.05', 'cinq', '100%'], 2 => ['0.05', '5%', '', '', '', '', '']],
            iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx)),
        );
    }

    /** @return iterable<string, array{\Closure(string): string}> */
    public static function workbookShapes(): iterable
    {
        yield 'as openspout writes it' => [static fn (string $part): string => $part];
        // A cell's and a line's reference may be left out, each then following the one before it.
        yield 'without references' => [static fn (string $part): string => (string) preg_replace('/ r="[A-Z]*[0-9]+"/', '', $part)];
        // A sheet's part may be named from the archive's root rather than beside the workbook.
        yield 'a sheet named from the root' => [static fn (string $part): string => str_replace('Target="worksheets/', 'Target="/xl/worksheets/', $part)];
    }

    /**
     * Which cells show a percentage is learnt as the rows are read, never for the whole sheet first: a workbook of
     * hundreds of thousands of rows is refused for its length, and does not first fill the worker's memory.
     */
    public function testTheCellsShownAsAPercentageAreLearntRowByRow(): void
    {
        $path = $this->percentWorkbook(static fn (string $row): string => str_repeat($row, 300_000));
        $rows = (new OpenSpoutReader(64 * 1024 * 1024, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx);
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();

        foreach ($rows as $row) {
            self::assertSame(['5%'], $row);
            break;
        }

        self::assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /** Rows named out of order, twice or far apart: each line keeps what its own first row shows, as openspout reads it. */
    public function testAPercentageIsReadOnItsOwnLineWhateverTheRowsOrder(): void
    {
        $path = $this->percentWorkbook(static fn (): string => '<row r="2"><c r="A2" s="1"><v>0.05</v></c></row>'
            .'<row r="4"><c r="A4"><v>0.05</v></c></row><row r="4"><c r="A4" s="1"><v>0.07</v></c></row>'
            .'<row r="3"><c r="A3" s="1"><v>0.08</v></c></row><row r="7"><c r="A7" s="1"><v>0.1</v></c></row>');

        $read = array_filter(iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx)));

        self::assertSame([2 => ['5%'], 4 => ['0.05'], 7 => ['10%']], $read);
    }

    /**
     * Excel keeps no more than 65,490 cell formats in a workbook, and openspout holds every one a file lists: more is a
     * file no spreadsheet wrote, refused before they are held.
     */
    #[DataProvider('tooManyFormats')]
    public function testAWorkbookListingMoreFormatsThanExcelKeepsIsRefused(string $formats): void
    {
        $path = $this->percentWorkbook(static fn (string $row): string => $row, $formats);

        $this->expectException(UnreadableSpreadsheet::class);
        iterator_to_array((new OpenSpoutReader(64 * 1024 * 1024, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx));
    }

    /** @return iterable<string, array{string}> */
    public static function tooManyFormats(): iterable
    {
        yield 'cell formats' => ['<cellXfs>'.str_repeat('<xf numFmtId="0"/>', 65_491).'</cellXfs>'];
        yield 'number formats' => ['<numFmts>'.implode('', \array_map(static fn (int $id): string => '<numFmt numFmtId="'.$id.'" formatCode="0"/>', range(200, 200 + 65_490))).'</numFmts><cellXfs><xf numFmtId="0"/></cellXfs>'];
    }

    /**
     * A template's code columns are formatted as Text, as a person formats a column in Excel: a reference typed
     * « 0012 » or a 13-digit barcode then stays what was typed rather than becoming 12 or 6.19123E+12. The format is
     * the column's, not only its first cell's, for it to hold on every line a person adds.
     */
    public function testAColumnWrittenAsTextKeepsWhatIsTypedThere(): void
    {
        $path = $this->path('xlsx');
        $keys = \array_map(static fn (int $column): string => 'column_'.$column, range(0, 52));
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Xlsx, [$keys], [0, 2, 27, 52]);

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $styles = (string) $zip->getFromName('xl/styles.xml');
        $zip->close();

        self::assertSame(4, preg_match_all('#<col min="([0-9]+)" max="\1" width="18" customWidth="1" style="([0-9]+)"/>#', self::between('<cols>', '</cols><sheetData>', $sheet), $columns));
        self::assertSame(['1', '3', '28', '53'], $columns[1], 'A, C, AB and BA');
        self::assertGreaterThan(0, preg_match_all('#<xf [^>]*?numFmtId="([0-9]+)"#', self::between('<cellXfs', '</cellXfs>', $styles), $all));
        foreach ($columns[2] as $style) {
            self::assertSame('49', $all[1][(int) $style], 'the column is formatted as Text');
        }
        self::assertSame([1 => $keys], iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx)));
    }

    /** A CSV carries no format, so a column asked for as Text changes nothing in it. */
    public function testACsvIsTheSameWhateverColumnIsAskedForAsText(): void
    {
        $plain = $this->path('csv');
        $asked = $this->path('csv');
        (new OpenSpoutWriter())->write($plain, SpreadsheetFormat::Csv, [['reference', 'name']]);
        (new OpenSpoutWriter())->write($asked, SpreadsheetFormat::Csv, [['reference', 'name']], [0]);

        self::assertSame(file_get_contents($plain), file_get_contents($asked));
    }

    /** A date cell is a date to Excel and a string to us, in the one notation every parser downstream agrees on. */
    public function testADateCellIsReadAsAnIsoDate(): void
    {
        $path = $this->typed([[new \DateTimeImmutable('2026-09-18 14:30:00')]]);

        self::assertSame('2026-09-18', iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx))[1][0]);
    }

    /**
     * What French Excel writes when it is asked for a CSV: semicolons, Windows-1252 and no byte-order mark. Read as
     * UTF-8 with commas it is one unreadable cell per line, so the file has to be sniffed rather than assumed.
     */
    public function testACsvFromFrenchExcelIsReadWithItsOwnSeparatorAndEncoding(): void
    {
        $path = $this->path('csv');
        $this->written[] = $path;
        file_put_contents($path, mb_convert_encoding("reference;name\nART-001;Écran café\n", 'Windows-1252', 'UTF-8'));

        self::assertSame(
            [1 => ['reference', 'name'], 2 => ['ART-001', 'Écran café']],
            iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Csv)),
        );
    }

    /**
     * The encoding is found on the whole file, never on its first pages, and an Arabic word tells Windows-1256 from
     * Windows-1252: Arabic writes letters in runs, French writes its accents alone or doubled.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function encodedFiles(): iterable
    {
        yield 'a short French file whose one accent is a Spanish name\'s' => ["number;name\nCLI-0001;MUÑOZ\n", 'Windows-1252'];
        yield 'French with guillemets, a no-break space and « créée »' => ["number;name\nCLI-0001;« Économie » créée à Nîmes\n", 'Windows-1252'];
        yield 'mostly ASCII with one three-letter Arabic word' => ["number;name\nCLI-0001;Quincaillerie Ben Salah\nCLI-0002;Atelier Mansour\nCLI-0003;نهج\n", 'CP1256'];
        yield 'Arabic and Latin side by side' => ["number;name\nCLI-0001;Quincaillerie الأمل Sfax\n", 'CP1256'];
        yield 'accents only past the first pages' => ["number;name\n".str_repeat("CLI-0001;Client\n", 5000)."CLI-0002;Société\n", 'Windows-1252'];
    }

    #[DataProvider('encodedFiles')]
    public function testACsvIsReadInTheEncodingItWasWrittenIn(string $text, string $encoding): void
    {
        $path = $this->path('csv');
        $bytes = 'CP1256' === $encoding ? iconv('UTF-8', 'CP1256', $text) : mb_convert_encoding($text, $encoding, 'UTF-8');
        file_put_contents($path, $bytes);

        $rows = iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Csv));

        self::assertSame(\array_map(static fn (string $line): array => explode(';', $line), explode("\n", rtrim($text, "\n"))), array_values($rows));
    }

    /** A character a chunk's edge cuts in two is judged whole: a long UTF-8 file stays UTF-8, a UTF-16 pair stays one. */
    public function testACharacterCutByTheEdgeOfAChunkIsReadWhole(): void
    {
        $utf8 = $this->path('csv');
        $text = "name\n".str_repeat("é😀ج\n", 30000);
        file_put_contents($utf8, $text);
        $utf16 = $this->path('csv');
        file_put_contents($utf16, "\xFF\xFE".mb_convert_encoding($text, 'UTF-16LE', 'UTF-8'));
        $reader = new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0));

        foreach ([$utf8, $utf16] as $path) {
            $rows = iterator_to_array($reader->rows($path, SpreadsheetFormat::Csv));
            self::assertCount(30001, $rows);
            self::assertSame([], array_filter($rows, static fn (array $row): bool => $row !== ['name'] && $row !== ['é😀ج']));
        }
    }

    /**
     * A copy the disk has no room for stops the reading in words: left unchecked, the reading went on over a copy cut
     * short, and the rows past the cut were never imported, with nothing said.
     */
    public function testACopyTheDiskHasNoRoomForIsSaidAsStorageFull(): void
    {
        $from = $this->path('csv');
        file_put_contents($from, mb_convert_encoding("name\nSociété\n", 'Windows-1252', 'UTF-8'));
        $to = $this->path('csv');
        @unlink($to);
        self::assertTrue(symlink('/dev/full', $to), 'a file whose every write finds no room');

        $this->expectException(StorageFull::class);
        CsvTranscoder::toUtf8($from, $to, TextEncoding::Windows1252);
    }

    /** The copy holds the text alone: a byte-order mark is no letter, and kept it would open the first column's name. */
    public function testTheUtf8CopyOfAUtf16FileCarriesNoByteOrderMark(): void
    {
        foreach (["\xFF\xFE" => 'UTF-16LE', "\xFE\xFF" => 'UTF-16BE'] as $mark => $encoding) {
            $from = $this->path('csv');
            file_put_contents($from, $mark.mb_convert_encoding("name\nشركة\n", $encoding, 'UTF-8'));
            $to = $this->path('csv');

            CsvTranscoder::toUtf8($from, $to, TextEncoding::Utf16);

            self::assertSame("name\nشركة\n", file_get_contents($to), $encoding);
        }
    }

    /** A file read in another encoding is read from a UTF-8 copy, gone once the reading ends, finished or not. */
    public function testTheCopyOfAFileReadInAnotherEncodingIsGoneOnceTheReadingEnds(): void
    {
        $copies = sys_get_temp_dir().'/twes-copies-'.bin2hex(random_bytes(6));
        mkdir($copies);
        $path = $this->path('csv');
        file_put_contents($path, mb_convert_encoding("name\nSociété\nCafé\n", 'Windows-1252', 'UTF-8'));
        $reader = new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0), $copies);

        $rows = $reader->rows($path, SpreadsheetFormat::Csv);
        foreach ($rows as $row) {
            self::assertSame(['name'], $row);
            self::assertCount(1, (array) glob($copies.'/*'), 'read from a copy');
            break;
        }
        unset($rows);
        $finished = iterator_to_array($reader->rows($path, SpreadsheetFormat::Csv));

        self::assertSame(['Café'], $finished[3]);
        self::assertSame([], glob($copies.'/*'));
        rmdir($copies);
    }

    /**
     * A workbook is a zip, and a few kilobytes of it can inflate to gigabytes, which the reader would then cache and
     * walk. What the zip says its parts inflate to is read before anything is opened.
     */
    public function testAWorkbookThatInflatesBeyondTheLimitIsRefusedBeforeItIsRead(): void
    {
        $path = $this->path('xlsx');
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Xlsx, [['number', 'name'], ['A-1', 'Alpha']]);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $zip->addFromString('xl/padding.xml', str_repeat(' ', self::MAX_INFLATED_BYTES));
        $zip->close();
        self::assertLessThan(self::MAX_INFLATED_BYTES / 10, (int) filesize($path), 'the file itself is small');

        $this->expectException(UnreadableSpreadsheet::class);
        iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx));
    }

    /** The zip library hands over a part whole whatever the directory says of its size: only what is read can be counted. */
    public function testAWorkbookWhoseDirectoryUnderstatesAPartIsRefusedOnceItInflatesTooFar(): void
    {
        $path = $this->path('xlsx');
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Xlsx, [['number', 'name'], ['A-1', 'Alpha']]);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $zip->addFromString('xl/padding.xml', str_repeat(' ', self::MAX_INFLATED_BYTES));
        $zip->close();
        $bytes = (string) file_get_contents($path);
        $directory = strrpos($bytes, "PK\x01\x02");
        self::assertIsInt($directory);
        file_put_contents($path, substr_replace($bytes, pack('V', 1000), $directory + 24, 4));
        self::assertTrue($zip->open($path));
        self::assertSame(1000, $zip->statName('xl/padding.xml')['size'] ?? null, 'the directory says a thousand bytes');
        $zip->close();

        $this->expectException(UnreadableSpreadsheet::class);
        $this->expectExceptionMessage('inflates to more than');
        iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx));
    }

    /**
     * A copy or a transfer that changed a byte leaves a part whose checksum is wrong, which the zip library says only once
     * asked for more than the part holds: refused before a row is handed over, never at the last one.
     */
    public function testAWorkbookWhosePartIsNotWhatItsChecksumSaysIsRefusedBeforeItsFirstRow(): void
    {
        $path = $this->percentWorkbook(static fn (string $row): string => str_repeat($row, 3));
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $checksum = $zip->statName('xl/worksheets/sheet1.xml')['crc'] ?? null;
        $zip->close();
        self::assertIsInt($checksum);
        // Written in the part's own header and in the archive's directory.
        file_put_contents($path, str_replace(pack('V', $checksum), pack('V', $checksum ^ 1), (string) file_get_contents($path), $changed));
        self::assertSame(2, $changed);

        $read = 0;
        try {
            foreach ((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx) as $cells) {
                ++$read;
            }
            self::fail('a damaged workbook is refused');
        } catch (UnreadableSpreadsheet $refused) {
            self::assertStringContainsString('has a part that cannot be read', $refused->getMessage());
        }
        self::assertSame(0, $read);
    }

    /** An encoding that writes « <! » in other bytes hides a document type from the search for one: no part may name it. */
    #[DataProvider('hidingEncodings')]
    public function testAPartInAnEncodingThatCouldHideADocumentTypeIsRefusedBeforeItIsParsed(string $xml): void
    {
        $path = $this->path('xlsx');
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Xlsx, [['number', 'name'], ['A-1', 'Alpha']]);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        self::assertTrue($zip->addFromString('xl/sharedStrings.xml', $xml));
        $zip->close();

        try {
            iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx));
            self::fail('a part in an encoding no spreadsheet application writes was read');
        } catch (UnreadableSpreadsheet $refused) {
            self::assertNull($refused->getPrevious(), 'refused by the scan, not by a parser that met it');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function hidingEncodings(): iterable
    {
        $hidden = '+ADwAIQ-D+AE8-CTYPE sst [+ADwAIQ-ENTITY e "Alpha"+AD4]+AD4-<sst/>';

        yield 'UTF-7' => ['<?xml version="1.0" encoding="UTF-7"?>'.$hidden];
        yield 'UTF-7 in single quotes, spaced out' => ["<?xml version='1.0' encoding = 'utf-7' ?>".$hidden];
        yield 'UTF-7 named in UTF-16' => ["\xFF\xFE".mb_convert_encoding('<?xml version="1.0" encoding="UTF-7"?>'.$hidden, 'UTF-16LE', 'UTF-8')];
        yield 'named past the first piece read' => ['<?xml version="1.0"'.str_repeat(' ', OpenSpoutReader::SCAN_CHUNK).'encoding="UTF-7"?>'.$hidden];
        yield 'EBCDIC, whatever it goes on to name' => ["\x4C\x6F\xA7\x94\x93\x40\x6F\x6E\x4C\xA2\xA2\xA3\x61\x6E"];
    }

    /** @return iterable<string, array{string}> */
    public static function plainEncodings(): iterable
    {
        yield 'none' => ['<?xml version="1.0"?>'];
        yield 'UTF-8 in lower case' => ['<?xml version="1.0" encoding="utf-8" standalone="yes"?>'];
        yield 'UTF-8 after its mark' => ["\xEF\xBB\xBF".'<?xml version="1.0" encoding="UTF-8"?>'];
        yield 'an older application\'s' => ['<?xml version="1.0" encoding="ISO-8859-1"?>'];
        yield 'an older Windows application\'s' => ['<?xml version="1.0" encoding="windows-1252"?>'];
    }

    #[DataProvider('plainEncodings')]
    public function testAPartInAnEncodingThatHidesNothingIsRead(string $declaration): void
    {
        $path = $this->path('xlsx');
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Xlsx, [['number', 'name'], ['A-1', 'Alpha']]);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        self::assertTrue($zip->addFromString('docProps/app.xml', $declaration.'<Properties/>'));
        $zip->close();

        self::assertSame([1 => ['number', 'name'], 2 => ['A-1', 'Alpha']], iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx)));
    }

    public function testAWorkbookWithinTheLimitIsRead(): void
    {
        $path = $this->path('xlsx');
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Xlsx, [['number', 'name'], ['A-1', 'Alpha']]);

        self::assertSame([1 => ['number', 'name'], 2 => ['A-1', 'Alpha']], iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx)));
    }

    /**
     * No workbook Excel, LibreOffice or openspout writes carries a document type declaration, and libxml2's handling of
     * one is where its known flaws are (CVE-2026-6653, no fix in the image's Debian): a part declaring one is refused
     * with its own reason before any XML of the file is parsed, whatever the part is called or how it is encoded.
     */
    #[DataProvider('declaredDocumentTypes')]
    public function testAWorkbookWhosePartDeclaresADocumentTypeIsRefusedBeforeItIsParsed(string $part, string $xml): void
    {
        $path = $this->path('xlsx');
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Xlsx, [['number', 'name'], ['A-1', 'Alpha']]);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        self::assertTrue($zip->addFromString($part, $xml));
        $zip->close();

        try {
            iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx));
            self::fail('a part declaring a document type was read');
        } catch (UnreadableSpreadsheet $refused) {
            self::assertSame(UnreadableSpreadsheet::DOCUMENT_TYPE, $refused->reason);
            self::assertNull($refused->getPrevious(), 'refused by the scan, not by a parser that met the declaration');
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function declaredDocumentTypes(): iterable
    {
        $strings = '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="1" uniqueCount="1"><si><t>&e;</t></si></sst>';
        $declaration = '<!DOCTYPE sst [<!ENTITY e "Alpha">]>';

        yield 'in the shared strings' => ['xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?>'."\n".$declaration.$strings];
        yield 'written in lower case' => ['xl/sharedStrings.xml', '<?xml version="1.0"?><!doctype sst>'.$strings];
        yield 'in a relationships part' => ['xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><!DOCTYPE Relationships><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>'];
        yield 'in a part with no .xml name' => ['xl/worksheets/sheet9.bin', '<?xml version="1.0"?><!DOCTYPE worksheet><worksheet/>'];
        yield 'encoded in UTF-16' => ['xl/sharedStrings.xml', "\xFF\xFE".mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?>'.$declaration.$strings, 'UTF-16LE', 'UTF-8')];
        // EBCDIC, which libxml2 recognises from its first bytes: « <?xml » then « <!DOCTYPE x> » in code page 037.
        yield 'encoded in EBCDIC' => ['xl/sharedStrings.xml', "\x4C\x6F\xA7\x94\x93\x40\x6F\x6E\x4C\x5A\xC4\xD6\xC3\xE3\xE8\xD7\xC5\x40\xA7\x6E"];
        // Across the boundary between two chunks of the scan, which reads a part a piece at a time.
        yield 'astride two chunks' => ['xl/sharedStrings.xml', '<?xml version="1.0"?><!--'.str_repeat(' ', OpenSpoutReader::SCAN_CHUNK - 30).'-->'.$declaration.$strings];
    }

    /**
     * What a part says of its own size makes the reader set that much memory aside before it reads a cell: a few bytes
     * would end the worker, where a file past a sheet's own bounds is refused as unreadable.
     */
    #[DataProvider('sizesNoSheetHas')]
    public function testAWorkbookDeclaringMoreColumnsThanASheetHasIsRefusedBeforeItIsRead(string $sheet): void
    {
        $this->expectException(UnreadableSpreadsheet::class);
        $this->expectExceptionMessage('more columns than a sheet has');
        $this->rowsOfASheet($sheet);
    }

    /** @return iterable<string, array{string}> */
    public static function sizesNoSheetHas(): iterable
    {
        yield 'by its dimension' => ['<dimension ref="A1:XFE9"/><sheetData><row r="1"><c r="A1"><v>1</v></c></row></sheetData>'];
        yield 'by a dimension of more letters' => ['<dimension ref="A1:AAAA9"/><sheetData><row r="1"><c r="A1"><v>1</v></c></row></sheetData>'];
        yield 'by a row' => ['<sheetData><row r="1" spans="1:16385"><c r="A1"><v>1</v></c></row></sheetData>'];
        yield 'by a row after others' => ['<sheetData><row r="1"><c r="A1"><v>1</v></c></row><row r="2" spans="1:9999999"/></sheetData>'];
        yield 'by a cell' => ['<sheetData><row r="1"><c r="XFE1"><v>1</v></c></row></sheetData>'];
    }

    /** The last column a sheet has is read, whichever part names it. */
    public function testAWorkbookAsWideAsASheetIsRead(): void
    {
        $rows = $this->rowsOfASheet('<dimension ref="A1:XFD1"/><sheetData><row r="1" spans="1:16384"><c r="XFD1"><v>7</v></c></row></sheetData>');

        self::assertCount(16_384, $rows[1]);
        self::assertSame('7', $rows[1][16_383]);
    }

    public function testAWorkbookWithNoDocumentTypeIsReadAsBefore(): void
    {
        $path = $this->path('xlsx');
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Xlsx, [['number', 'name'], ['A-1', '<!DOCTYPE html> typed in a cell']]);

        self::assertSame([1 => ['number', 'name'], 2 => ['A-1', '<!DOCTYPE html> typed in a cell']], iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx)));
    }

    public function testAFileThatIsNotASpreadsheetIsRefusedByName(): void
    {
        $path = $this->path('xlsx');
        $this->written[] = $path;
        file_put_contents($path, 'this is not a workbook');

        $this->expectException(UnreadableSpreadsheet::class);
        iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx));
    }

    /**
     * A file that cannot be written is a disk or a library refusing, worth trying again; a bug while the rows are made is
     * not, and must not read as one (audit 2026-10-06, G-12).
     */
    public function testAnErrorWhileTheRowsAreMadeIsNotTakenForAFileThatCouldNotBeWritten(): void
    {
        $path = $this->path('csv');
        $this->written[] = $path;
        $rows = (static function (): iterable {
            yield ['a'];

            throw new \LogicException('a row mapping went wrong');
        })();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('a row mapping went wrong');
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Csv, $rows);
    }

    public function testAPlaceThatCannotTakeTheFileIsAFileThatCouldNotBeWritten(): void
    {
        $this->expectException(UnwritableSpreadsheet::class);
        (new OpenSpoutWriter())->write('/nonexistent-directory/export.csv', SpreadsheetFormat::Csv, [['a']]);
    }

    /** What a part holds between two marks, failing the case when either is missing. */
    private static function between(string $start, string $end, string $part): string
    {
        $from = strpos($part, $start);
        $to = false === $from ? false : strpos($part, $end, $from);
        self::assertNotFalse($to, \sprintf('%s…%s in %s', $start, $end, $part));

        return substr($part, $from + \strlen($start), $to - $from - \strlen($start));
    }

    /**
     * @param list<list<string>> $rows
     *
     * @return iterable<int, list<string>>
     */
    private function roundTrip(array $rows, SpreadsheetFormat $format): iterable
    {
        $path = $this->path($format->extension());
        (new OpenSpoutWriter())->write($path, $format, $rows);

        return (new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, $format);
    }

    /**
     * A workbook whose cells carry their real types, as Excel's own files do: openspout decides a cell's kind from the
     * PHP type it is handed, so an int and a float become numeric cells and a date becomes a date cell.
     *
     * @param list<list<\DateTimeImmutable|float|int|string>> $rows
     */
    private function typed(array $rows): string
    {
        // Two adjustments, both so that the fixture is a file EXCEL would write rather than one openspout would.
        // openspout interpolates a float straight into the sheet's XML, so PHP's `precision` of 14 truncates it on the
        // way in and the reader could never be shown the digits Excel stores; and it writes a date as a bare serial
        // number with no date format on the cell, which is exactly the shape a reader cannot tell from a number.
        // Modelling the dependency's own defaults here would make the case pass while testing nothing.
        $precision = ini_set('precision', '17');
        $date = (new Style())->withFormat('yyyy-mm-dd');

        try {
            $path = $this->path('xlsx');
            $writer = new XlsxWriter();
            $writer->openToFile($path);
            foreach ($rows as $row) {
                $writer->addRow(new Row(\array_map(
                    static fn (\DateTimeImmutable|float|int|string $value): Cell => Cell::fromValue($value, $value instanceof \DateTimeInterface ? $date : null),
                    $row,
                )));
            }
            $writer->close();

            return $path;
        } finally {
            ini_set('precision', false === $precision ? '14' : $precision);
        }
    }

    /**
     * A workbook written part by part, its first sheet's rows made from one holding 0.05 shown as « 5% ».
     *
     * @param \Closure(string): string $rows
     */
    private function percentWorkbook(\Closure $rows, string $formats = '<cellXfs><xf numFmtId="0"/><xf numFmtId="9"/></cellXfs>'): string
    {
        $path = $this->path('xlsx');
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Xlsx, [['x']]);
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="'.$main.'">'.$formats.'</styleSheet>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="'.$main.'"><sheetData>'.$rows('<row><c s="1"><v>0.05</v></c></row>').'</sheetData></worksheet>');
        $zip->close();

        return $path;
    }

    /** @return array<int, list<string>> the rows of a workbook whose one sheet holds this */
    private function rowsOfASheet(string $sheet): array
    {
        $path = $this->path('xlsx');
        (new OpenSpoutWriter())->write($path, SpreadsheetFormat::Xlsx, [['x']]);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$sheet.'</worksheet>');
        $zip->close();

        return iterator_to_array((new OpenSpoutReader(self::MAX_INFLATED_BYTES, new ScratchFiles(0)))->rows($path, SpreadsheetFormat::Xlsx));
    }

    private function path(string $extension): string
    {
        $path = sys_get_temp_dir().'/twes-spreadsheet-'.bin2hex(random_bytes(6)).'.'.$extension;
        $this->written[] = $path;

        return $path;
    }
}
