<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Whether this request has already committed a unit of work. A failure after one is not « nothing was kept »: the
 * request must not be sent again as if it had done nothing (`BusyListener`), since what committed would be made twice.
 * Whether its last unit ended on a commit, nothing begun since, says more: its work was made (`AnswerLostAfterCommit`),
 * where a record kept apart before the work, a failed sign-in counted, is no longer the last once the work's unit began.
 */
final class CommittedWork implements StagedUntilCommit, ResetInterface
{
    private int $depth = 0;

    private bool $any = false;

    private bool $endedOnACommit = false;

    public function begin(): void
    {
        if (0 === $this->depth++) {
            $this->endedOnACommit = false;
        }
    }

    public function commit(): void
    {
        if (0 === --$this->depth) {
            $this->any = true;
            $this->endedOnACommit = true;
        }
    }

    public function rollBack(): void
    {
        --$this->depth;
    }

    /**
     * Whether a unit of work is open here now. The connection's own answer cannot say it: under the tests every case runs
     * inside a transaction of its own, so it always answers yes, and a guard reading it would never catch a write made
     * outside its change.
     */
    public function open(): bool
    {
        return $this->depth > 0;
    }

    /** Whether an outermost unit of work of this request committed. */
    public function any(): bool
    {
        return $this->any;
    }

    /** Whether its last outermost unit of work committed, and no other began after it. */
    public function endedOnACommit(): bool
    {
        return $this->endedOnACommit;
    }

    public function reset(): void
    {
        $this->depth = 0;
        $this->any = false;
        $this->endedOnACommit = false;
    }
}
