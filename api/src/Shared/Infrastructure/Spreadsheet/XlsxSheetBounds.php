<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Spreadsheet;

use App\Shared\Application\Spreadsheet\UnreadableSpreadsheet;

/**
 * A sheet's size, as Excel bounds it: 1,048,576 rows of 16,384 columns. openspout sets a row's cells aside from what the
 * sheet, the row or a cell's reference says of its width, before any of them is read: a few bytes naming a hundred
 * million columns would take all the worker's memory, so a workbook wider than a sheet can be is refused first.
 */
final class XlsxSheetBounds
{
    public const int LAST_LINE = 1_048_576;
    public const int COLUMNS = 16_384;

    /**
     * Every part is read, whatever its name, since a relationship may name a sheet anything; what is no XML ends at its
     * first bytes. A part broken further on is left to openspout, which reads no further either.
     *
     * @throws UnreadableSpreadsheet
     */
    public static function refuseWiderThanASheet(string $path): void
    {
        $zip = new \ZipArchive();
        if (true !== $zip->open($path, \ZipArchive::RDONLY)) {
            // Not a zip at all: the reader says so in its own words.
            return;
        }
        $quiet = libxml_use_internal_errors(true);
        try {
            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $part = $zip->getStreamIndex($index);
                if (false === $part) {
                    continue;
                }
                try {
                    if (self::isWiderThanASheet(\XMLReader::fromStream($part, flags: \LIBXML_NONET))) {
                        throw new UnreadableSpreadsheet(\sprintf('"%s" names more columns than a sheet has.', basename($path)));
                    }
                } finally {
                    fclose($part);
                }
            }
        } finally {
            $zip->close();
            libxml_clear_errors();
            libxml_use_internal_errors($quiet);
        }
    }

    /** « A1 » is column 0, « AB7 » column 27; null for more letters than a sheet's last column, « XFD », has. */
    public static function columnOf(string $reference): ?int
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

    private static function isWiderThanASheet(\XMLReader $part): bool
    {
        // A part whose bytes were damaged warns as it is read; the reader that opens the workbook next refuses it in its own words.
        while (@$part->read()) {
            if (\XMLReader::ELEMENT !== $part->nodeType) {
                continue;
            }
            $tooWide = match ($part->localName) {
                // « A1:M13 », or « A1 » alone for a sheet of one cell.
                'dimension' => self::isOutside(explode(':', (string) $part->getAttribute('ref'))[1] ?? ''),
                // « 1:5 », the first column a row uses and the last.
                'row' => (int) (explode(':', (string) $part->getAttribute('spans'))[1] ?? 0) > self::COLUMNS,
                'c' => self::isOutside((string) $part->getAttribute('r')),
                default => false,
            };
            if ($tooWide) {
                return true;
            }
        }

        return false;
    }

    private static function isOutside(string $reference): bool
    {
        // The first letters alone name the column: a reference of another shape is openspout's to refuse.
        if (1 !== preg_match('/^[A-Z]+/', $reference, $letters)) {
            return false;
        }
        $column = self::columnOf($letters[0]);

        return null === $column || $column >= self::COLUMNS;
    }
}
