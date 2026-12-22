<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Erasure\Application;

/**
 * A row that would come back names a record deleted since: nothing stands in its way, the record is what is missing, and
 * put back first it lets the undo through. The undo puts back all or nothing.
 */
final class ErasureNamesDeleted extends \DomainException
{
    /**
     * @param string      $table the table where the undo stopped
     * @param string|null $names the table the missing record was in, null when it could not be told
     */
    public function __construct(public readonly string $table, public readonly ?string $names, ?\Throwable $previous = null)
    {
        parent::__construct(\sprintf('A row of %s cannot come back: the %s it names was deleted since.', $table, $names ?? 'record'), 0, $previous);
    }
}
