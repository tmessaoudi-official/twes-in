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
 * is a column the subject does not read back (a product's home), which stays as the file left it. What a value put back
 * leads to is said as the file's report says it: the drafts a customer's regime put back refuses, a number to check.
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
     * An undo goes back through the rows from the last to the first: a value two rows passed along (a barcode taken off
     * one product and given to the next, a record two rows changed one after the other) is free again only that way.
     * Forward, the file's own order.
     *
     * @param array<string, list<array{id: Uuid, identity: array<string, string>, changes: list<array{column: string, before: string, after: string}>}>> $changed what the run changed, by table
     */
    public function putBack(Company $company, DeclaresImport $import, array $changed, ?Uuid $actorUserId, bool $forward = false): ChangesPutBack
    {
        $subjects = [] === $changed ? [] : $this->records->subjects();
        $labelled = [];
        foreach ($changed as $table => $rows) {
            $subject = $subjects[$table] ?? throw new \LogicException(\sprintf('An import changed rows of %s, which is no record.', $table));
            $labels = $this->store->labels($company->getId(), $subject, \array_map(static fn (array $row): Uuid => $row['id'], $rows));
            foreach ($forward ? $rows : array_reverse($rows) as $row) {
                $label = $labels[$row['id']->toRfc4122()] ?? implode(' ', array_intersect_key($row['identity'], array_flip($import->identityColumns())));
                $labelled[$table][] = ['id' => $row['id'], 'label' => $label, 'identity' => $row['identity'], 'changes' => $row['changes']];
            }
        }

        return $this->pass($company, $import, $labelled, $actorUserId, $forward);
    }

    /**
     * What an undo was refused, tried once more now that the records the file created are gone: one of them may have held
     * the value, a barcode the file moved to a new product.
     */
    public function tryAgain(Company $company, DeclaresImport $import, ChangesPutBack $done, ?Uuid $actorUserId): ChangesPutBack
    {
        return $done->with($this->pass($company, $import, $done->refused, $actorUserId, false));
    }

    /** @param array<string, list<array{id: Uuid, label: string, identity: array<string, string>, changes: list<array{column: string, before: string, after: string}>}>> $changed in the order to write them */
    private function pass(Company $company, DeclaresImport $import, array $changed, ?Uuid $actorUserId, bool $forward): ChangesPutBack
    {
        if ([] === $changed) {
            return new ChangesPutBack();
        }
        if (!$import instanceof ReadsImportedCells) {
            throw new \LogicException(\sprintf('The import of %s changed records, and reads none of their cells to put them back.', $import->key()));
        }
        $records = $written = $kept = $noted = $again = [];
        $identity = $import->identityColumns();
        foreach ($changed as $table => $rows) {
            foreach ($rows as $row) {
                ['id' => $id, 'label' => $label] = $row;
                $changes = array_values(array_filter($row['changes'], static fn (array $change): bool => !\in_array($change['column'], $import->notPutBack(), true)));
                if ([] === $changes) {
                    continue;
                }
                $columns = array_values(array_unique([...$identity, ...array_column($changes, 'column')]));
                // Read as the file named them: one of several is found by the value the undo expects to find there.
                $named = [...$row['identity'], ...array_filter(array_column($changes, $forward ? 'before' : 'after', 'column'), static fn (string $was): bool => '' !== $was)];
                $now = $import->cellsOf($company, $id, $columns, $named);
                if (null === $now) {
                    $kept[self::cell($id, '')] = ['label' => $label, 'column' => null, 'reason' => self::GONE];
                    continue;
                }
                /** @var array<string, string> $targets by column */
                $targets = [];
                $waiting = [];
                foreach ($changes as $change) {
                    $cell = self::cell($id, $change['column']);
                    if (!\array_key_exists($change['column'], $now)) {
                        $kept[$cell] = ['label' => $label, 'column' => $change['column'], 'reason' => self::NOT_PUT_BACK];
                        continue;
                    }
                    [$was, $wanted] = $forward ? [$change['before'], $change['after']] : [$change['after'], $change['before']];
                    if ($now[$change['column']] !== $was) {
                        // Another row's change to the same cell was refused: this one waits for it, and is said with it.
                        if (self::REFUSED === ($kept[$cell]['reason'] ?? null)) {
                            $waiting[] = $change['column'];
                        } else {
                            $kept[$cell] = ['label' => $label, 'column' => $change['column'], 'reason' => self::CHANGED_SINCE];
                        }
                        continue;
                    }
                    $targets[$change['column']] = $wanted;
                }
                $notes = new RowNotes();
                $refused = [] === $targets ? [] : $this->write($company, $import, $id, $now, $identity, $targets, $named, $actorUserId, $notes, $forward);
                foreach ($refused as $column) {
                    $kept[self::cell($id, $column)] = ['label' => $label, 'column' => $column, 'reason' => self::REFUSED];
                }
                foreach (array_diff(array_keys($targets), $refused) as $column) {
                    $records[$id->toRfc4122()] = $label;
                    $written[self::cell($id, $column)] = true;
                }
                $left = [...$refused, ...$waiting];
                if ([] !== $left) {
                    $again[$table][] = ['id' => $id, 'label' => $label, 'identity' => $row['identity'], 'changes' => array_values(array_filter($changes, static fn (array $change): bool => \in_array($change['column'], $left, true)))];
                }
                foreach ($notes->all() as $note) {
                    // Of the values put back alone: what else the row says stood before the undo, and stands after it.
                    if (null !== $note['column'] && isset($targets[$note['column']]) && !\in_array($note['column'], $refused, true)) {
                        $noted[self::cell($id, $note['column']).' '.$note['code']] = ['label' => $label, 'column' => $note['column'], 'code' => $note['code'], 'params' => $note['params']];
                    }
                }
            }
        }

        return new ChangesPutBack($records, $written, $kept, $noted, $again);
    }

    private static function cell(Uuid $id, string $column): string
    {
        return $id->toRfc4122().' '.$column;
    }

    /**
     * One record, written without the values refused, one refusal after another until the rest is written: a row says
     * the faults of its cells together, but a fault met while writing only alone.
     *
     * @param array<string, string> $now      the record's cells as it stands
     * @param list<string>          $identity
     * @param array<string, string> $targets  the values to write, by column
     * @param array<string, string> $named    the cells saying which of several the values speak of, by column
     * @param RowNotes              $notes    what the values written say, kept once they are
     * @param bool                  $forward  whether they are the file's own, written again
     *
     * @return list<string> the columns that did not end at the value wanted
     */
    private function write(Company $company, DeclaresImport&ReadsImportedCells $import, Uuid $id, array $now, array $identity, array $targets, array $named, ?Uuid $actorUserId, RowNotes $notes, bool $forward): array
    {
        $refused = [];
        while ([] !== $targets) {
            try {
                return [...$refused, ...$this->tried($company, $import, $id, $now, $identity, $targets, $named, $actorUserId, $notes, $forward)];
            } catch (RowRejected $rejected) {
                $atFault = self::atFault($rejected, array_keys($targets), $import->writtenBeside());
                $refused = [...$refused, ...$atFault];
                $targets = array_diff_key($targets, array_flip($atFault));
            }
        }

        return $refused;
    }

    /**
     * The values a refusal is about: the columns it names, or those written beside one it names (a pack's number of
     * pieces beside its code); every one of them for a refusal naming none, as nothing says which to leave out.
     *
     * @param non-empty-list<string> $columns the columns being written
     * @param array<string, string>  $beside  the column each is written with, by column
     *
     * @return non-empty-list<string>
     */
    private static function atFault(RowRejected $rejected, array $columns, array $beside): array
    {
        $named = \array_map(static fn (RowRejected $fault): ?string => $fault->column, $rejected->all());
        $atFault = array_values(array_intersect($columns, $named));
        if ([] === $atFault) {
            $atFault = array_values(array_filter($columns, static fn (string $column): bool => \in_array($beside[$column] ?? '', $named, true)));
        }

        return [] === $atFault ? $columns : $atFault;
    }

    /**
     * One record, in a transaction of its own inside the undo's, so a value refused leaves the others to be put back.
     *
     * @param array<string, string> $now      the record's cells as it stands
     * @param list<string>          $identity
     * @param array<string, string> $targets  the values to write, by column
     * @param array<string, string> $named    the cells saying which of several the values speak of, by column
     * @param RowNotes              $notes    what the values written say, kept once they are
     * @param bool                  $forward  whether they are the file's own, written again
     *
     * @return list<string> the columns that did not end at the value wanted
     *
     * @throws RowRejected when a value is refused, and nothing was written
     */
    private function tried(Company $company, DeclaresImport&ReadsImportedCells $import, Uuid $id, array $now, array $identity, array $targets, array $named, ?Uuid $actorUserId, RowNotes $notes, bool $forward): array
    {
        $values = [];
        foreach ($identity as $column) {
            $values[$column] = $now[$column] ?? '';
        }
        $beside = $import->writtenBeside();
        foreach ($targets as $column => $value) {
            $values[$column] = $value;
            $other = $beside[$column] ?? null;
            if ('' !== $value && null !== $other && !isset($targets[$other])) {
                $values[$other] = $named[$other] ?? '';
            }
        }
        $values = array_filter($values, static fn (string $value): bool => '' !== $value);
        $inPlaceOf = array_intersect_key($now, $targets);
        $columns = array_values(array_unique([...$identity, ...array_keys($targets), ...array_keys($values)]));
        $context = new ImportContext(Uuid::v7(), columns: $columns, puttingBack: true, restoring: $forward);
        $tried = new RowNotes();
        $this->transactions->run(static function () use ($company, $import, $values, $inPlaceOf, $context, $actorUserId, $tried): void {
            $done = $import->import($company, new ImportRecord(1, $values, inPlaceOf: $inPlaceOf), ImportMode::Upsert, $actorUserId, $tried, $context);
            if (RowImported::Created === $done || [] !== $context->createdRecords() || [] !== $context->removedRecords()) {
                throw new \LogicException('Putting back what an import changed writes the record found again, and nothing else.');
            }
        });
        $notes->keep($tried);
        $after = $import->cellsOf($company, $id, array_keys($targets), [...$named, ...array_filter($targets, static fn (string $value): bool => '' !== $value)]) ?? throw new \LogicException('A record just written back is there.');

        // A cell emptied may show another of several, given since: what the file had left there is gone all the same.
        return array_values(array_filter(array_keys($targets), static fn (string $column): bool => '' === $targets[$column]
            ? '' !== ($after[$column] ?? '') && $after[$column] === $now[$column]
            : ($after[$column] ?? '') !== $targets[$column]));
    }
}
