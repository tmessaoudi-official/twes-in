<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Domain\Repository;

use App\ImportExport\Domain\Exception\ImportJobFileGone;
use App\ImportExport\Domain\Model\ImportJob;
use App\ImportExport\Domain\ValueObject\ImportJobKind;
use App\ImportExport\Domain\ValueObject\ImportJobStatus;
use Symfony\Component\Uid\Uuid;

interface ImportJobRepository
{
    /** Keeps a new job and its file's bytes, a job of no file none, inside the caller's transaction. */
    public function add(ImportJob $job, ?string $bytes): void;

    /**
     * The company's job of this kind and target, sent by this account, still queued or running: asking again while
     * it runs answers the same job rather than a second one.
     */
    public function liveFor(Uuid $companyId, Uuid $accountId, ImportJobKind $kind, Uuid $targetId): ?ImportJob;

    /** The company's job with this id, sent by this account; null for any other. */
    public function ofIdFor(Uuid $companyId, Uuid $id, Uuid $accountId): ?ImportJob;

    /** The job with this id, whatever its company: the worker finds a job before it acts for its company. */
    public function ofId(Uuid $id): ?ImportJob;

    /** Marks a queued job as running, committed at once; false when it was not queued any more. */
    public function claim(Uuid $id): bool;

    /** @throws ImportJobFileGone when the job keeps no file */
    public function bytesOf(Uuid $id): string;

    /**
     * Ends a job not ended yet, with what came of it, and drops the file it was sent; inside the caller's transaction
     * when there is one, so the end of a file imported is stored with what it imported.
     *
     * @param array<string, mixed>|null       $report
     * @param list<array<string, mixed>>|null $effects what the work said beyond its subject, as an answer says it
     * @param string|null                     $made    the file a list was written as, kept in its place for its person
     */
    public function end(Uuid $id, ImportJobStatus $status, ?string $reason, ?array $report, ?array $effects, \DateTimeImmutable $at, ?string $made = null): void;

    /** Forgets every job sent before this moment, ended or not, with its file; says how many. */
    public function forgetSentBefore(\DateTimeImmutable $before): int;
}
