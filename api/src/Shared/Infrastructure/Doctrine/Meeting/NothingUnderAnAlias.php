<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Meeting;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Uid\Uuid;

/**
 * Keeps a merge and a write that names the record it merges away from missing each other. A record merged away stays,
 * switched off, so a contact, a photo or a draft written while the merge ran would pass its foreign key and land on it,
 * where no screen shows it. Each record a flush newly names is held as its foreign key is about to hold it, which waits
 * for a merge under way, and one merged since it was read refuses the write, which is sent again and finds the record
 * kept. One already known to be merged away when it was read is left to the use case that named it: a document keeps
 * the party it printed. Read from what is flushed, so a new association is held with no call to remember; a record named
 * by its id alone, across two modules, is held by the records engine, which knows what each column names.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final readonly class NothingUnderAnAlias
{
    /** The association by which an entity merged away names the one kept. */
    private const string KEPT = 'mergedInto';

    public function onFlush(OnFlushEventArgs $event): void
    {
        $manager = $event->getObjectManager();
        $named = [];
        foreach ([...$manager->getUnitOfWork()->getScheduledEntityInsertions(), ...$manager->getUnitOfWork()->getScheduledEntityUpdates()] as $entity) {
            foreach ($this->newlyNamed($manager, $entity) as [$class, $id]) {
                $named[$class][$id] = $id;
            }
        }
        ksort($named);
        foreach ($named as $class => $ids) {
            $this->hold($manager, $class, array_values($ids));
        }
    }

    /** @return iterable<array{class-string, string}> the class and id of each record that merges and that the entity did not name before */
    private function newlyNamed(EntityManagerInterface $manager, object $entity): iterable
    {
        $work = $manager->getUnitOfWork();
        $changes = $work->getEntityChangeSet($entity);
        foreach ($manager->getClassMetadata($entity::class)->getAssociationNames() as $association) {
            $target = \is_array($changes[$association] ?? null) ? $changes[$association][1] : null;
            // One created by the same flush cannot have been merged by anyone yet.
            if (self::KEPT === $association || !\is_object($target) || $work->isScheduledForInsert($target)) {
                continue;
            }
            $record = $manager->getClassMetadata($target::class);
            if (!$record->hasAssociation(self::KEPT)) {
                continue;
            }
            // One only named through another record, an invoice's customer on its credit note, reads as merged into none
            // until it is loaded.
            $manager->initializeObject($target);
            if (null !== $record->getFieldValue($target, self::KEPT)) {
                continue;
            }
            $id = $record->getIdentifierValues($target)['id'] ?? null;
            yield [$record->getName(), $id instanceof Uuid ? $id->toRfc4122() : throw new \LogicException(\sprintf('A %s that merges is named by its id.', $record->getName()))];
        }
    }

    /**
     * @param class-string $class
     * @param list<string> $ids
     *
     * @throws MergedMeanwhile
     */
    private function hold(EntityManagerInterface $manager, string $class, array $ids): void
    {
        $record = $manager->getClassMetadata($class);
        $connection = $manager->getConnection();
        // In the ids' order, as a merge locks them; the lock reads the row as the merge it waited for left it.
        $kept = $connection->fetchFirstColumn(
            \sprintf('SELECT %s FROM %s WHERE id = ANY(CAST(:ids AS uuid[])) ORDER BY id FOR KEY SHARE', $connection->quoteSingleIdentifier($record->getSingleAssociationJoinColumnName(self::KEPT)), $connection->quoteSingleIdentifier($record->getTableName())),
            ['ids' => '{'.implode(',', $ids).'}'],
        );
        if ([] !== array_filter($kept, static fn (mixed $into): bool => null !== $into)) {
            throw new MergedMeanwhile(\sprintf('A %s named here was merged into another since it was read.', $record->getTableName()));
        }
    }
}
