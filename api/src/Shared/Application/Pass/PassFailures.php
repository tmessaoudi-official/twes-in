<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\Pass;

/**
 * What a pass over a list of independent items (the companies, the deletes past their window) does with one that fails:
 * it is said, and the pass goes on to the next.
 */
interface PassFailures
{
    /**
     * Says it, and lets go what the item left unsaved, which the next item's own write would otherwise try again and be
     * refused for. Every record read before is let go with it: a pass keeps ids and reads each item again.
     *
     * @param array<string, scalar> $context the placeholders of `$said`; `{reason}` is the failure's own
     */
    public function letGo(\Throwable $failure, string $said, array $context = []): void;

    /**
     * Says it only, for what fails once the item's own work is committed.
     *
     * @param array<string, scalar> $context
     */
    public function say(\Throwable $failure, string $said, array $context = []): void;
}
