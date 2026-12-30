<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application;

use App\Records\Application\Merge\MergeConflict;
use Symfony\Component\Uid\Uuid;

/** The records engine's rows, read and moved by table name, every statement naming the company. */
interface RecordStore
{
    /**
     * The records of the subject the company has among the ids, each named as a person reads it, locked until the
     * transaction ends so that nothing comes to name one between the count and the delete.
     *
     * @param list<Uuid> $ids
     *
     * @return array<string, string> label by id, the ids the company does not have left out
     */
    public function lockedLabels(Uuid $companyId, RecordSubject $subject, array $ids): array;

    /**
     * The records of the subject the company has among the ids, each named as a person reads it, for a screen to read.
     *
     * @param list<Uuid> $ids
     *
     * @return array<string, string> label by id, the ids the company does not have left out
     */
    public function labels(Uuid $companyId, RecordSubject $subject, array $ids): array;

    /**
     * What names each record, by the references that make it used, leaving out the rows among the records themselves:
     * those go in the same delete.
     *
     * @param list<Uuid>            $ids
     * @param list<RecordReference> $references
     *
     * @return array<string, non-empty-list<array{table: string, column: string, count: int}>> by record id, those named
     *                                                                                         by nothing left out
     */
    public function uses(Uuid $companyId, array $ids, array $references): array;

    /**
     * Deletes the records with the rows that belong to them, copying each under the removal by the statement that
     * deletes it.
     *
     * @param list<Uuid>            $ids
     * @param list<RecordReference> $owned the references whose rows go with the records
     */
    public function remove(Uuid $companyId, Uuid $removalId, RecordSubject $subject, array $ids, array $owned): void;

    /**
     * Empties every link the references hold to the records, but on rows going in the same delete, each row another
     * version; what each held is copied under the removal, for the restore to write back. Runs before the records go,
     * whose foreign keys the links would hold.
     *
     * @param list<Uuid>            $ids
     * @param list<RecordReference> $cleared the references the delete empties
     *
     * @return list<array{table: string, column: string, count: int}> the rows each reference emptied, those emptying none left out
     */
    public function clear(Uuid $companyId, Uuid $removalId, array $ids, array $cleared): array;

    /**
     * Holds the company's records of a table that sit under one another, until the transaction ends: taken before any of
     * their rows, as whoever moves one takes it.
     */
    public function holdTree(Uuid $companyId, string $table): void;

    /**
     * Whether the record to keep sits, through the reference that holds a subject's records under one another, under
     * one of those merged into it.
     *
     * @param list<Uuid> $mergedIds
     */
    public function descendsFrom(Uuid $companyId, Uuid $keptId, array $mergedIds, RecordReference $holding): bool;

    /**
     * Points every row the references move from the merged record at the record kept, noting each under the merge for
     * its undo; a row the record kept already has a twin of is copied under the merge and deleted instead.
     *
     * @param list<RecordReference> $moving the references a merge moves
     *
     * @throws MergeConflict when a unique index refuses a row moved
     */
    public function moveTo(Uuid $companyId, Uuid $mergeId, Uuid $keptId, Uuid $mergedId, array $moving): void;

    /**
     * Makes the copies, in the bin and in an erasure, of the rows the merge moved what the rows themselves become when it
     * is undone, before any is put back: each names the record merged away again, so its own restore, or the erasure's
     * undo, brings it back there. What went with
     * the record kept, a row of its own or a link its delete emptied, was the merged record's: it joins the merge's own
     * copies, which its undo puts back. What the merge changed of a copied row beyond its links is noted under the
     * delete that took it instead, for that delete's restore to read back (`MergeChanges::noted`).
     *
     * @param list<RecordReference> $naming what names the subject
     */
    public function takeCopiesBack(Uuid $companyId, Uuid $mergeId, string $subject, Uuid $keptId, array $naming): void;

    /**
     * Points back at the record merged away every row the merge moved that still names the record kept; one filed
     * elsewhere since stays as it was set. A row moved whole whose value was changed since stays with the record kept, or
     * stays gone from it, and the record merged away finds its own again as the merge took it.
     *
     * @param list<RecordReference> $naming what names the subject, which says the documents whose lines move back
     *
     * @return list<array{table: string, count: int}> the rows whose value changed since stays with the record kept
     *
     * @throws RemovalConflict when something made since stands in a row's way
     */
    public function moveBack(Uuid $companyId, Uuid $mergeId, array $naming): array;

    /**
     * Puts every copied row back, all or nothing, then writes back each link the delete emptied where it is still empty,
     * its row still there and, for a record under another of its kind, no loop made; and lets the copy go.
     *
     * @return list<array{table: string, column: string, count: int}> the links not written back, those leaving none left out
     *
     * @throws RemovalConflict when something made since stands in a row's way
     */
    public function restore(Uuid $companyId, Uuid $removalId): array;

    /**
     * The deletes still held that took a record of a kind withheld from the person the subject was narrowed to
     * (`RecordSubject::forWhoever`), none when it withholds none.
     *
     * @return list<string>
     */
    public function removalsWithheld(Uuid $companyId, RecordSubject $subject): array;

    /** Lets go of what a delete noted beyond its records (`MergeChanges`), once its restore read it back. */
    public function forgetChanges(Uuid $companyId, Uuid $removalId): void;

    /**
     * Deletes the copy, and says which files its rows named that nothing names any more, for the caller to let go.
     *
     * @return list<Uuid>
     */
    public function forget(Uuid $companyId, Uuid $removalId): array;

    /**
     * The records among the ids already merged into another, by a merge not undone: aliases no merge or delete takes any
     * more, or removed.
     *
     * @param list<Uuid> $ids
     *
     * @return list<string>
     */
    public function mergedAwayAmong(Uuid $companyId, RecordSubject $subject, array $ids): array;

    /**
     * Holds until the transaction ends every document whose row, or a line of which, a merge of these records would point
     * elsewhere, and every record of another kind it would (a product filed under a category): before what the modules
     * hold of the records, since issuing or sending a document holds it first and takes its goods after, and before the
     * records, since saving what names them holds it first and names them after.
     *
     * @param non-empty-list<Uuid>  $mergedIds
     * @param list<RecordReference> $naming    what names the subject's records
     */
    public function lockDocumentsToMove(Uuid $companyId, array $mergedIds, array $naming): void;

    /**
     * The same for the undo of a merge: every document it moved, or moved a line of, and every such record. One being sent meanwhile is waited
     * for, and read as it then stands.
     *
     * @param list<RecordReference> $naming what names the subject's records
     */
    public function lockMovedDocuments(Uuid $companyId, Uuid $mergeId, array $naming): void;

    /**
     * Holds every row a merge moved until the transaction ends, once its documents and the records are held: against its own
     * save, not against being named, as a receipt names a product whose category the merge moved.
     */
    public function lockMoved(Uuid $companyId, Uuid $mergeId): void;

    /**
     * The first of the subject's columns that must agree in which the records hold different values, if any.
     *
     * @param list<Uuid> $ids
     */
    public function disagreeing(Uuid $companyId, RecordSubject $subject, array $ids): ?string;

    /**
     * Switches the records merged away off and points them at the record kept, noting both columns under the merge, so
     * that its undo switches them back on and lets them go.
     *
     * @param list<Uuid> $mergedIds
     */
    public function alias(Uuid $companyId, Uuid $mergeId, RecordSubject $subject, Uuid $keptId, array $mergedIds): void;

    /**
     * What names the record kept and is dated at or after the moment by its reference's trading column, among the rows
     * a merge would not move: the record kept traded since.
     *
     * @param list<RecordReference> $transacting
     *
     * @return list<array{table: string, count: int}> by table, those with no row left out
     */
    public function tradedSince(Uuid $companyId, Uuid $keptId, array $transacting, \DateTimeImmutable $since): array;

    /**
     * What a merge would move from each record to the record kept, and what would stay naming it, by table.
     *
     * @param list<Uuid>            $ids
     * @param list<RecordReference> $naming
     *
     * @return array<string, array{moves: list<array{table: string, count: int}>, stays: list<array{table: string, count: int}>}> by record id
     */
    public function merging(Uuid $companyId, array $ids, array $naming): array;
}
