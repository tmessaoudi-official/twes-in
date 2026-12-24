<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Infrastructure\Doctrine;

use App\Records\Application\MergedAway;
use App\Records\Application\RecordCatalogue;
use App\Records\Application\RecordLink;
use App\Records\Application\RecordReference;
use App\Records\Application\RecordUse;
use App\Shared\Infrastructure\Doctrine\Meeting\DeletedMeanwhile;
use App\Shared\Infrastructure\Doctrine\Meeting\MergedMeanwhile;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;
use Symfony\Component\Uid\Uuid;

/**
 * Keeps a write naming another module's record by its id alone from missing a merge or a delete of it under way. No
 * foreign key makes such a write wait or fails it, so a price list saved while its customer was merged away would price
 * for nobody, and an order would name a product the shop no longer keeps. Each record a flush newly names is held until
 * the transaction ends, as a foreign key would hold it, and one merged or deleted since it was read refuses the write,
 * which is sent again and finds what stands. The columns are the ones each module declares (`DeclaresRecordReferences`),
 * so a new one is held with no call to remember; one mapped as an association is `NothingUnderAnAlias`'s and its foreign
 * key's.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final readonly class NamedRecordsHeld
{
    /** The association by which an entity merged away names the one kept. */
    private const string KEPT = 'mergedInto';

    public function __construct(private RecordCatalogue $catalogue)
    {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        $manager = $event->getObjectManager();
        $work = $manager->getUnitOfWork();
        $named = [];
        foreach ([...$work->getScheduledEntityInsertions(), ...$work->getScheduledEntityUpdates()] as $entity) {
            foreach ($this->newlyNamed($manager, $entity) as [$subject, $id]) {
                $named[$subject][$id->toRfc4122()] = $id;
            }
        }
        ksort($named);
        foreach ($named as $subject => $ids) {
            $this->hold($manager, $subject, $ids);
        }
    }

    /** @return iterable<array{string, Uuid}> the subject and id of each record the entity names by id alone and did not before */
    private function newlyNamed(EntityManagerInterface $manager, object $entity): iterable
    {
        $metadata = $manager->getClassMetadata($entity::class);
        $changes = null;
        foreach ($this->catalogue->references() as $reference) {
            if ($reference->table !== $metadata->getTableName() || !$this->mayGo($reference)) {
                continue;
            }
            // Null for a column mapped as an association, or kept in the database alone.
            $field = $metadata->fieldNames[$reference->column] ?? null;
            if (null === $field) {
                continue;
            }
            $changes ??= $manager->getUnitOfWork()->getEntityChangeSet($entity);
            $id = \is_array($changes[$field] ?? null) ? $changes[$field][1] : null;
            if ($id instanceof Uuid && null !== $reference->subject && self::names($metadata, $entity, $reference)) {
                yield [$reference->subject, $id];
            }
        }
    }

    /**
     * Whether the record the column names can go while the row is written. A document is deleted as a draft only: what
     * belongs to one can meet its delete, while what merely uses one, a stock movement, names it once issued.
     */
    private function mayGo(RecordReference $reference): bool
    {
        return null !== $reference->subject
            && RecordUse::Ignored !== $reference->onDelete
            && RecordLink::Id === $reference->link
            && null === $reference->belowTable
            && (RecordUse::Owned === $reference->onDelete || null === $this->catalogue->subject($reference->subject)->whereColumn);
    }

    /**
     * Whether the row is one whose column names this subject: an attachment names whatever its type says.
     *
     * @param ClassMetadata<object> $metadata
     */
    private static function names(ClassMetadata $metadata, object $entity, RecordReference $reference): bool
    {
        if (null === $reference->whereColumn) {
            return true;
        }
        $said = $metadata->getFieldValue($entity, $metadata->getFieldForColumn($reference->whereColumn));

        return $reference->whereValue === ($said instanceof \BackedEnum ? $said->value : $said);
    }

    /**
     * @param array<string, Uuid> $ids
     *
     * @throws MergedMeanwhile
     * @throws DeletedMeanwhile
     */
    private function hold(EntityManagerInterface $manager, string $subject, array $ids): void
    {
        $read = [];
        foreach ($ids as $key => $id) {
            $read[$key] = $this->read($manager, $subject, $id);
        }
        // One created by the same flush cannot have gone, and is not in the database yet.
        $ids = array_filter($ids, static fn (string $key): bool => null === $read[$key] || !$manager->getUnitOfWork()->isScheduledForInsert($read[$key]), \ARRAY_FILTER_USE_KEY);
        if ([] === $ids) {
            return;
        }
        $aliased = MergedAway::Aliased === $this->catalogue->subject($subject)->mergedAway;
        $connection = $manager->getConnection();
        // In the ids' order, as a merge locks them; the lock reads the row as what it waited for left it.
        $standing = $connection->fetchAllKeyValue(
            \sprintf('SELECT id::text, %s FROM %s WHERE id = ANY(CAST(:ids AS uuid[])) ORDER BY id FOR KEY SHARE', $aliased ? 'merged_into_id IS NOT NULL' : 'false', $connection->quoteSingleIdentifier($subject)),
            ['ids' => '{'.implode(',', array_keys($ids)).'}'],
        );
        foreach (array_keys($ids) as $key) {
            if (!isset($standing[$key])) {
                throw new DeletedMeanwhile(\sprintf('A %s named here was deleted since it was read.', $subject));
            }
            // One merged away before it was read is the use case's to refuse or to keep: a draft keeps what it names.
            if (true === $standing[$key] && null !== $read[$key] && null === $manager->getClassMetadata($read[$key]::class)->getFieldValue($read[$key], self::KEPT)) {
                throw new MergedMeanwhile(\sprintf('A %s named here was merged into another since it was read.', $subject));
            }
        }
    }

    /** The record as this unit of work read it, null when it did not. */
    private function read(EntityManagerInterface $manager, string $subject, Uuid $id): ?object
    {
        $work = $manager->getUnitOfWork();
        foreach (array_keys($work->getIdentityMap()) as $class) {
            if ($manager->getClassMetadata($class)->getTableName() !== $subject) {
                continue;
            }
            $record = $work->tryGetById($id, $class);
            if (\is_object($record)) {
                $manager->initializeObject($record);

                return $record;
            }
        }

        return null;
    }
}
