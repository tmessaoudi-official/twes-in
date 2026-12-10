<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Domain\ValueObject;

/**
 * What a job of the import worker does: a file sent run (imported or previewed), an import taken back (« Annuler cet
 * import »), what that undo took put back from « Récemment supprimés », or a list written as a file. Each writes or reads
 * as many rows as the file holds, which no request bears once a file may hold more than one request has time for.
 */
enum ImportJobKind: string
{
    case Run = 'run';
    case Undo = 'undo';
    case Restore = 'restore';
    case Export = 'export';
}
