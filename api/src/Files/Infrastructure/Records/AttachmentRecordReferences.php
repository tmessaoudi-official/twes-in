<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Files\Infrastructure\Records;

use App\Records\Application\DeclaresRecordReferences;
use App\Records\Application\RecordReference;

final readonly class AttachmentRecordReferences implements DeclaresRecordReferences
{
    public function subjects(): array
    {
        return [];
    }

    public function references(): array
    {
        return [RecordReference::ignored('attachment', 'entity_id', null, 'A record a person deletes with files of its own declares them owned, as the draft expense and the draft quote do; this covers the subjects nobody deletes or merges, a stock loss and the company\'s logo.')];
    }
}
