<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application\RemovedFiles;

use Symfony\Component\Uid\Uuid;

/** A file taken off a record, as the bin shows it. */
final readonly class RemovedFile
{
    /**
     * @param string             $name          the file's name as it was sent
     * @param string|null        $parentLabel   how the record reads (an expense's reference, a product's name); null when it has
     *                                          none yet, such as a draft quote
     * @param \DateTimeImmutable $undoableUntil until when the bin offers it
     * @param string             $restorePath   the record's own address putting the file back
     */
    public function __construct(
        public Uuid $id,
        public string $kind,
        public string $name,
        public Uuid $parentId,
        public ?string $parentLabel,
        public \DateTimeImmutable $removedAt,
        public \DateTimeImmutable $undoableUntil,
        public string $restorePath,
    ) {
    }
}
