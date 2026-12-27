<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Undo;

/** What an import's undo took back cannot be put back: goods counted or gone out since stand in its way. */
final class ImportNotRestored extends \RuntimeException
{
    /** @param non-empty-list<array{reference: string, location: string, reason: string}> $stands each product and place in the way */
    public function __construct(public readonly array $stands)
    {
        parent::__construct(\sprintf('The stock of %s at %s stands otherwise since the import was undone: it is not put back.', $stands[0]['reference'], $stands[0]['location']));
    }
}
