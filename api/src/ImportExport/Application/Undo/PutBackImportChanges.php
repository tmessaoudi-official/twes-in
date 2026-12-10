<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Undo;

use App\ImportExport\Application\DeclaresImport;
use App\ImportExport\Application\ImportContext;
use App\ImportExport\Application\ImportMode;
use App\ImportExport\Application\ImportRecord;
use App\ImportExport\Application\RowImported;
use App\ImportExport\Application\RowNotes;
use App\ImportExport\Application\RowRejected;
use App\Records\Application\RecordCatalogue;
use App\Records\Application\RecordStore;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * What a file changed in records already there, written back cell by cell through the subject's own import, so every
 * rule a file meets holds for the value put back: a cell someone changed since keeps their value and is said, a record
 * gone since is said and never made again, a value the rules refuse today stays as the file left it, and is said, as
 * is a column the subject does not read back (a product's home), which stays as the file left it.
 * Forward, the bin's restore of the undo, writes the file's values again over the ones the undo put back.
 */
final readonly class PutBackImportChanges
{
    public const string CHANGED_SINCE = 'changed_since';
    public const string GONE = 'gone';
    public const string REFUSED = 'refused';
    public const string NOT_PUT_BACK = 'not_put_back';

    public function __construct(
        private RecordCatalogue $records,
        private RecordStore $store,
        private Transactions $transactions,
    ) {
    }

    /**
     * @param array<string, list<array{id: Uuid, identity: array<string, string>, changes: list<array{column: string, before: string, after: string}>}>> $changed what the run changed, by table
     *
     * @return array{putBack: list<string>, kept: list<array{label: string, column: ?string, reason: string}>}
     */
    public function putBack(Company $company, DeclaresImport $import, array $changed, ?Uuid $actorUserId, bool $forward = false): array
    {
        $putBack = $kept = [];
        if ([] === $changed) {
            return ['putBack' => $putBack, 'kept' => $kept];
        }
        if (!$import instanceof ReadsImportedCells) {
            throw new \LogicException(\sprintf('The import of %s changed records, and reads none of their cells to put them back.', $import->key()));
        }
        $subjects = $this->records->subjects();
        foreach ($changed as $table => $rows) {
            $subject = $subjects[$table] ?? throw new \LogicException(\sprintf('An import changed rows of %s, which is no record.', $table));
            $labels = $this->store->labels($company->getId(), $subject, array_map(static fn (array $row): Uuid => $row['id'], $rows));
            foreach ($rows as $row) {
                $label = $labels[$row['id']->toRfc4122()] ?? implode(' ', $row['identity']);
                $changes = array_values(array_filter($row['changes'], static fn (array $change): bool => !\in_array($change['column'], $import->notPutBack(), true)));
                if ([] === $changes) {
                    continue;
                }
                $identity = $import->identityColumns();
                $columns = array_values(array_unique([...$identity, ...array_column($changes, 'column')]));
                $now = $import->cellsOf($company, $row['id'], $columns);
                if (null === $now) {
                    $kept[] = ['label' => $label, 'column' => null, 'reason' => self::GONE];
                    continue;
                }
                /** @var array<string, string> $targets by column */
                $targets = [];
                foreach ($changes as $change) {
                    if (!\array_key_exists($change['column'], $now)) {
                        $kept[] = ['label' => $label, 'column' => $change['column'], 'reason' => self::NOT_PUT_BACK];
                        continue;
                    }
                    [$was, $wanted] = $forward ? [$change['before'], $change['after']] : [$change['after'], $change['before']];
                    if ($now[$change['column']] !== $was) {
                        $kept[] = ['label' => $label, 'column' => $change['column'], 'reason' => self::CHANGED_SINCE];
                        continue;
                    }
                    $targets[$change['column']] = $wanted;
                }
                if ([] === $targets) {
                    continue;
                }
                $refused = $this->write($company, $import, $row['id'], $now, $identity, $targets, $actorUserId);
                foreach ($refused as $column) {
                    $kept[] = ['label' => $label, 'column' => $column, 'reason' => self::REFUSED];
                }
                if (\count($refused) < \count($targets)) {
                    $putBack[] = $label;
                }
            }
        }

        return ['putBack' => $putBack, 'kept' => $kept];
    }

    /**
     * One record, in a transaction of its own inside the undo's, so a value refused leaves the others to be put back.
     *
     * @param array<string, string> $now      the record's cells as it stands
     * @param list<string>          $identity
     * @param array<string, string> $targets  the values to write, by column
     *
     * @return list<string> the columns that did not end at the value wanted
     */
    private function write(Company $company, DeclaresImport&ReadsImportedCells $import, Uuid $id, array $now, array $identity, array $targets, ?Uuid $actorUserId): array
    {
        $values = [];
        foreach ($identity as $column) {
            $values[$column] = $now[$column] ?? '';
        }
        $emptied = [];
        foreach ($targets as $column => $value) {
            if ('' === $value) {
                $emptied[] = $column;
            } else {
                $values[$column] = $value;
            }
        }
        $values = array_filter($values, static fn (string $value): bool => '' !== $value);
        $columns = array_values(array_unique([...$identity, ...array_keys($targets)]));
        $context = new ImportContext(Uuid::v7(), columns: $columns, puttingBack: true);
        try {
            $this->transactions->run(static function () use ($company, $import, $values, $emptied, $context, $actorUserId): void {
                $done = $import->import($company, new ImportRecord(1, $values, emptied: $emptied), ImportMode::Upsert, $actorUserId, new RowNotes(), $context);
                if (RowImported::Created === $done || [] !== $context->createdRecords() || [] !== $context->removedRecords()) {
                    throw new \LogicException('Putting back what an import changed writes the record found again, and nothing else.');
                }
            });
        } catch (RowRejected) {
            return array_keys($targets);
        }
        $after = $import->cellsOf($company, $id, array_keys($targets)) ?? throw new \LogicException('A record just written back is there.');

        return array_values(array_filter(array_keys($targets), static fn (string $column): bool => ($after[$column] ?? '') !== $targets[$column]));
    }
}
