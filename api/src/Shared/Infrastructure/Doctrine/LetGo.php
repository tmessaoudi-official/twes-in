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
 *
 * A record let go still holds cycles (its rows point back at it) that only PHP's cycle collector frees, and PHP raises
 * its trigger each time a collection finds little, as the many long-lived services of a booted kernel make it: a file of
 * thousands of rows was then not collected once before it ended (`make measure-imports`), about 3 KB a row of garbage
 * on top of what the import holds. Once the buffered roots pass PHP's own default trigger they are collected here, every
 * few hundred rows.
 */
final readonly class LetGo
{
    public const int COLLECTED_PAST_ROOTS = 10_000;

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
        if (gc_status()['roots'] > self::COLLECTED_PAST_ROOTS) {
            gc_collect_cycles();
        }
    }
}
