<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Http;

use App\ImportExport\Application\ImportReport;
use App\ImportExport\Application\Undo\ImportUndone;
use App\ImportExport\Application\UnreadableImport;
use App\Shared\Application\Spreadsheet\TextEncoding;
use App\Shared\Application\Spreadsheet\UnreadableSpreadsheet;

/** What a file imported or previewed says to the screen, run at once or as a job: one shape for both. */
final class ImportAnswers
{
    /** @return array<string, mixed> */
    public static function report(ImportReport $report, ?TextEncoding $encoding): array
    {
        return ['committed' => $report->committed, 'created' => $report->created, 'updated' => $report->updated, 'unchanged' => $report->unchanged, 'rejected' => $report->rejected, 'changes' => $report->changes, 'notes' => $report->notes, 'alreadyImportedAt' => $report->alreadyImportedAt?->format(\DATE_ATOM), 'encoding' => $encoding?->value, 'run' => $report->run?->toRfc4122()];
    }

    /**
     * A file refused whole: what refused it, and the columns it names.
     *
     * @return array{error: string, columns: list<string>, limit: ?int, encoding: ?string}
     */
    public static function unreadable(UnreadableSpreadsheet|UnreadableImport $refused, ?TextEncoding $encoding): array
    {
        return $refused instanceof UnreadableImport
            ? ['error' => $refused->reason, 'columns' => $refused->columns, 'limit' => $refused->limit, 'encoding' => $encoding?->value]
            : ['error' => $refused->reason, 'columns' => [], 'limit' => null, 'encoding' => $encoding?->value];
    }

    /**
     * What an import's undo did, as the undo answers it and its job keeps it.
     *
     * @return array{removal: string|null, removed: list<array{id: string, label: string}>, kept: list<array{id: string, label: string, uses: list<array{table: string, column: string, count: int}>}>, rowsKept: list<array{label: string, reason: string}>, stockTakenBack: list<array{reference: string, location: string, quantity: string}>, stockKept: list<array{reference: string, location: string, reason: string}>, costsKept: list<string>, updated: int, changesPutBack: list<string>, changesKept: list<array{label: string, column: ?string, reason: string}>, changesNoted: list<array{label: string, column: string, code: string, params: array<string, string|int>}>}
     */
    public static function undone(ImportUndone $undone): array
    {
        return [
            'removal' => $undone->removal?->toRfc4122(),
            'removed' => $undone->removed,
            'kept' => $undone->kept,
            'rowsKept' => $undone->rowsKept,
            'stockTakenBack' => $undone->stockTakenBack,
            'stockKept' => $undone->stockKept,
            'costsKept' => $undone->costsKept,
            'updated' => $undone->updated,
            'changesPutBack' => $undone->changesPutBack,
            'changesKept' => $undone->changesKept,
            'changesNoted' => $undone->changesNoted,
        ];
    }
}
