<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;

/**
 * Takes a record out of the unit of work with the rows it owns, as a long import does after each line so that a flush
 * walks only what is still being written. A locked re-read (`Query::HINT_REFRESH`) gives the record collections not yet
 * loaded, and Doctrine's detach does not load them: the rows the line itself wrote would stay managed, pointing at a
 * record no longer known, and the next flush refuses them. Such a collection is loaded first, from the rows already
 * managed, so the detach reaches every one.
 */
final readonly class LetGo
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function detach(object $record): void
    {
        $class = $this->entityManager->getClassMetadata($record::class);
        foreach ($class->associationMappings as $field => $association) {
            if (!$association->isToMany() || !$association->isCascadeDetach()) {
                continue;
            }
            $rows = $class->getFieldValue($record, $field);
            if ($rows instanceof PersistentCollection && !$rows->isInitialized()) {
                $rows->initialize();
            }
        }
        $this->entityManager->detach($record);
    }
}
