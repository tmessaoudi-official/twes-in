<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Domain\Repository;

use App\ImportExport\Domain\Exception\ImportJobFileGone;
use App\ImportExport\Domain\Model\ImportJob;
use App\ImportExport\Domain\ValueObject\ImportJobStatus;
use Symfony\Component\Uid\Uuid;

interface ImportJobRepository
{
    /** Keeps a new job and its file's bytes, inside the caller's transaction. */
    public function add(ImportJob $job, string $bytes): void;

    /** The company's job with this id, sent by this account; null for any other. */
    public function ofIdFor(Uuid $companyId, Uuid $id, Uuid $accountId): ?ImportJob;

    /** The job with this id, whatever its company: the worker finds a job before it acts for its company. */
    public function ofId(Uuid $id): ?ImportJob;

    /** Marks a queued job as running, committed at once; false when it was not queued any more. */
    public function claim(Uuid $id): bool;

    /** @throws ImportJobFileGone when the job keeps no file */
    public function bytesOf(Uuid $id): string;

    /**
     * Ends a job not ended yet, with what came of it, and drops its file; inside the caller's transaction when there is
     * one, so the end of a file imported is stored with what it imported.
     *
     * @param array<string, mixed>|null $report
     */
    public function end(Uuid $id, ImportJobStatus $status, ?string $reason, ?array $report, \DateTimeImmutable $at): void;

    /** Forgets every job sent before this moment, ended or not, with its file; says how many. */
    public function forgetSentBefore(\DateTimeImmutable $before): int;
}
