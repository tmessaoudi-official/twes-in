<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application;

use Symfony\Component\Uid\Uuid;

/**
 * One run of a file, as every row of it sees it: the id the run is kept under once committed, which what a row writes
 * elsewhere may carry to read as the import's, the switches the person ticked among those the subject offers,
 * whether it is the preview, rolled back whatever it finds, so a row asks for nothing a preview cannot keep, and the
 * subject's columns as this person may see them, the ones a row found again is compared over.
 *
 * It also keeps what no row of the run changes, read for the first row that asks: who imports and what they may see, the
 * company's units, taxes and custom fields. Read again for each row, a file of 2000 rows ran some fifty thousand queries
 * and came close to the time a request is given.
 */
final class ImportContext
{
    /** @var array<string, mixed> */
    private array $known = [];

    /** @var array<string, array<string, Uuid>> what the rows created, by table and id */
    private array $created = [];

    /** @var array<string, list<array{id: Uuid, what: array<string, mixed>}>> what the rows removed, by table */
    private array $removed = [];

    /** @var array<string, list<array{id: Uuid, identity: array<string, string>, changes: list<array{column: string, before: string, after: string}>}>> what the rows changed, by table */
    private array $changed = [];

    private bool $proofAsked = false;

    /**
     * @param list<string>          $ticked  the keys of the subject's switches the person ticked
     * @param list<string>          $columns the subject's columns for this company and person
     * @param array<string, string> $chosen  the answer of each of the subject's switches that is a choice, by its key
     * @param list<ImportRecord>    $records the file's rows, for a subject whose row depends on the whole file (a file
     *                                       replacing a list reads which rows it names before it drops the others)
     */
    public function __construct(
        public readonly Uuid $runId,
        private readonly array $ticked = [],
        public readonly bool $dryRun = false,
        public readonly array $columns = [],
        private readonly array $chosen = [],
        public readonly array $records = [],
        /** Whether this is an import taken back, a record being put back as it was rather than a file read */
        public readonly bool $puttingBack = false,
        /** Whether what is put back is what the import wrote, its undo being taken back in its turn */
        public readonly bool $restoring = false,
    ) {
    }

    /**
     * Notes a row the run created, by its table: « Annuler cet import » takes back what nothing uses of it, and only
     * that. A subject notes every row it creates, the record and any row created beside it that is not the record's own
     * (a link to another record, a vendor's code), but never one it only changed.
     */
    public function created(string $table, Uuid $id): void
    {
        $this->created[$table][$id->toRfc4122()] = $id;
    }

    /**
     * Notes a row the run removed, by its table, with what puts it back (`$what`, as the subject reads it again):
     * « Annuler cet import » hands it to the subject's PutsBackImportRemovals.
     *
     * @param array<string, mixed> $what
     */
    public function removed(string $table, Uuid $id, array $what): void
    {
        $this->removed[$table][] = ['id' => $id, 'what' => $what];
    }

    /** @return array<string, list<array{id: Uuid, what: array<string, mixed>}>> what the rows removed, by table */
    public function removedRecords(): array
    {
        return $this->removed;
    }

    /**
     * Notes a record a row found again and changed, with each cell before and after as the file writes it (RowNotes'
     * changes): « Annuler cet import » writes the cells back as they were, through the subject's own import.
     *
     * @param array<string, string>                                      $identity the cells the row was found again by,
     *                                                                             which name the record once it is gone,
     *                                                                             and those saying which of several the
     *                                                                             row spoke of (a pack's code)
     * @param list<array{column: string, before: string, after: string}> $changes
     */
    public function changed(string $table, Uuid $id, array $identity, array $changes): void
    {
        if ([] !== $changes) {
            $this->changed[$table][] = ['id' => $id, 'identity' => $identity, 'changes' => $changes];
        }
    }

    /** @return array<string, list<array{id: Uuid, identity: array<string, string>, changes: list<array{column: string, before: string, after: string}>}>> what the rows changed, by table */
    public function changedRecords(): array
    {
        return $this->changed;
    }

    /** @return array<string, list<Uuid>> what the rows created, by table */
    public function createdRecords(): array
    {
        return \array_map(array_values(...), $this->created);
    }

    /**
     * Notes that a row changes what asks who is at the screen again (a vendor's bank details): the run asks the proof once
     * every row is read, so a file refused for its rows never asks it for nothing.
     */
    public function asksProof(): void
    {
        $this->proofAsked = true;
    }

    public function proofAsked(): bool
    {
        return $this->proofAsked;
    }

    public function ticked(string $switch): bool
    {
        return \in_array($switch, $this->ticked, true);
    }

    /** The answer chosen for a switch that is a choice, null for one the subject does not offer. */
    public function chosen(string $switch): ?string
    {
        return $this->chosen[$switch] ?? null;
    }

    /**
     * What `$read` answers, read once in the run under `$key`: the key names what is read and every value it depends on.
     *
     * @template T
     *
     * @param \Closure(): T $read
     *
     * @return T
     */
    public function once(string $key, \Closure $read): mixed
    {
        if (!\array_key_exists($key, $this->known)) {
            $this->known[$key] = $read();
        }

        /* @var T */
        return $this->known[$key];
    }
}
