<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Doctrine;

use App\ImportExport\Domain\Model\ImportRun;
use App\ImportExport\Domain\Repository\ImportRunRepository;
use App\Shared\Infrastructure\Doctrine\Rows;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineImportRunRepository implements ImportRunRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function holdFile(Uuid $companyId, string $subject, string $contentHash): void
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('A file is held inside the transaction that imports it.');
        }
        $connection->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['import-file:'.$companyId->toRfc4122().':'.$subject.':'.$contentHash]);
    }

    public function lastOf(Uuid $companyId, string $subject, string $contentHash): ?ImportRun
    {
        /** @var ImportRun|null $run */
        $run = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(ImportRun::class, 'r')
            ->where('r.company = :company')
            ->andWhere('r.subject = :subject')
            ->andWhere('r.contentHash = :hash')
            ->andWhere('r.undoneAt IS NULL')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('subject', $subject)
            ->setParameter('hash', $contentHash)
            ->orderBy('r.at', \SortDirection::Descending)
            ->addOrderBy('r.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $run;
    }

    public function lastPairingOf(Uuid $companyId, string $subject): array
    {
        /** @var ImportRun|null $run */
        $run = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(ImportRun::class, 'r')
            ->where('r.company = :company')
            ->andWhere('r.subject = :subject')
            ->andWhere('r.pairing IS NOT NULL')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('subject', $subject)
            ->orderBy('r.at', \SortDirection::Descending)
            ->addOrderBy('r.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $run?->getPairing() ?? [];
    }

    public function save(ImportRun $run): void
    {
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        // Nothing reads it back in the request that wrote it, and an import's unit of work is kept small on purpose.
        $this->entityManager->detach($run);
    }

    public function ofId(Uuid $companyId, Uuid $id): ?ImportRun
    {
        return $this->entityManager->getRepository(ImportRun::class)->findOneBy(['company' => $companyId, 'id' => $id]);
    }

    public function lockedOfId(Uuid $companyId, Uuid $id): ?ImportRun
    {
        /** @var ImportRun|null $run */
        $run = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(ImportRun::class, 'r')
            ->where('r.company = :company')
            ->andWhere('r.id = :id')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('id', $id, 'uuid')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $run;
    }

    public function ofUndoRemoval(Uuid $companyId, Uuid $removalId): ?ImportRun
    {
        /** @var ImportRun|null $run */
        $run = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(ImportRun::class, 'r')
            ->where('r.company = :company')
            ->andWhere('r.undoRemovalId = :removal')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('removal', $removalId, 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $run;
    }

    public function since(Uuid $companyId, array $subjects, \DateTimeImmutable $since): array
    {
        if ([] === $subjects) {
            return [];
        }
        /** @var list<ImportRun> $runs */
        $runs = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(ImportRun::class, 'r')
            ->where('r.company = :company')
            ->andWhere('r.subject IN (:subjects)')
            ->andWhere('r.at >= :since')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('subjects', $subjects)
            ->setParameter('since', $since)
            ->orderBy('r.at', \SortDirection::Descending)
            ->addOrderBy('r.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $runs;
    }

    public function saveCreated(Uuid $companyId, Uuid $runId, array $created): void
    {
        $connection = $this->entityManager->getConnection();
        foreach ($created as $table => $ids) {
            if (1 !== preg_match('/^[a-z][a-z0-9_]*$/D', $table)) {
                throw new \InvalidArgumentException(\sprintf('"%s" is not a table name.', $table));
            }
            // Five thousand rows at most, sent a few hundred a statement.
            foreach (array_chunk($ids, 500) as $chunk) {
                $values = $parameters = [];
                foreach ($chunk as $index => $id) {
                    $values[] = \sprintf('(:id%1$d, :company, :run, :table, :record%1$d)', $index);
                    $parameters['id'.$index] = Uuid::v7()->toRfc4122();
                    $parameters['record'.$index] = $id->toRfc4122();
                }
                $connection->executeStatement(
                    'INSERT INTO import_run_record (id, company_id, run_id, table_name, record_id) VALUES '.implode(', ', $values),
                    [...$parameters, 'company' => $companyId->toRfc4122(), 'run' => $runId->toRfc4122(), 'table' => $table],
                );
            }
        }
    }

    public function createdBy(Uuid $companyId, Uuid $runId): array
    {
        $created = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT table_name, record_id FROM import_run_record WHERE company_id = :company AND run_id = :run ORDER BY table_name, id',
            ['company' => $companyId->toRfc4122(), 'run' => $runId->toRfc4122()],
        ) as $row) {
            if (!\is_string($row['table_name']) || !\is_string($row['record_id'])) {
                throw new \LogicException('A created record names its table and its id.');
            }
            $created[$row['table_name']][] = Uuid::fromString($row['record_id']);
        }

        return $created;
    }

    public function saveRemoved(Uuid $companyId, Uuid $runId, array $removed): void
    {
        $connection = $this->entityManager->getConnection();
        foreach ($removed as $table => $rows) {
            if (1 !== preg_match('/^[a-z][a-z0-9_]*$/D', $table)) {
                throw new \InvalidArgumentException(\sprintf('"%s" is not a table name.', $table));
            }
            foreach ($rows as $row) {
                $connection->executeStatement(
                    'INSERT INTO import_run_removal (id, company_id, run_id, table_name, record_id, what) VALUES (:id, :company, :run, :table, :record, :what)',
                    [
                        'id' => Uuid::v7()->toRfc4122(),
                        'company' => $companyId->toRfc4122(),
                        'run' => $runId->toRfc4122(),
                        'table' => $table,
                        'record' => $row['id']->toRfc4122(),
                        'what' => json_encode($row['what'], \JSON_THROW_ON_ERROR),
                    ],
                );
            }
        }
    }

    public function removedBy(Uuid $companyId, Uuid $runId): array
    {
        $removed = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT table_name, record_id, what FROM import_run_removal WHERE company_id = :company AND run_id = :run ORDER BY id',
            ['company' => $companyId->toRfc4122(), 'run' => $runId->toRfc4122()],
        ) as $row) {
            $what = \is_string($row['what']) ? json_decode($row['what'], true, flags: \JSON_THROW_ON_ERROR) : null;
            if (!\is_string($row['table_name']) || !\is_string($row['record_id']) || !\is_array($what)) {
                throw new \LogicException('A removed record names its table, its id and what puts it back.');
            }
            $named = [];
            foreach ($what as $key => $value) {
                if (!\is_string($key)) {
                    throw new \LogicException('What puts a removed record back is named, part by part.');
                }
                $named[$key] = $value;
            }
            $removed[$row['table_name']][] = ['id' => Uuid::fromString($row['record_id']), 'what' => $named];
        }

        return $removed;
    }

    public function saveChanged(Uuid $companyId, Uuid $runId, array $changed): void
    {
        $connection = $this->entityManager->getConnection();
        foreach ($changed as $table => $rows) {
            if (1 !== preg_match('/^[a-z][a-z0-9_]*$/D', $table)) {
                throw new \InvalidArgumentException(\sprintf('"%s" is not a table name.', $table));
            }
            foreach ($rows as $row) {
                $connection->executeStatement(
                    'INSERT INTO import_run_change (id, company_id, run_id, table_name, record_id, identity, changes) VALUES (:id, :company, :run, :table, :record, :identity, :changes)',
                    [
                        'id' => Uuid::v7()->toRfc4122(),
                        'company' => $companyId->toRfc4122(),
                        'run' => $runId->toRfc4122(),
                        'table' => $table,
                        'record' => $row['id']->toRfc4122(),
                        'identity' => json_encode($row['identity'], \JSON_THROW_ON_ERROR),
                        'changes' => json_encode($row['changes'], \JSON_THROW_ON_ERROR),
                    ],
                );
            }
        }
    }

    public function forgetChanges(\DateTimeImmutable $ended, \DateTimeImmutable $madeBefore): int
    {
        return (int) $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM import_run_change c USING import_run r WHERE r.id = c.run_id AND (r.undoable_until < :ended OR (r.undoable_until IS NULL AND r.at < :made))',
            ['ended' => $ended->format('Y-m-d H:i:s'), 'made' => $madeBefore->format('Y-m-d H:i:s')],
        );
    }

    public function changedBy(Uuid $companyId, Uuid $runId): array
    {
        $changed = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT table_name, record_id, identity, changes FROM import_run_change WHERE company_id = :company AND run_id = :run ORDER BY id',
            ['company' => $companyId->toRfc4122(), 'run' => $runId->toRfc4122()],
        ) as $row) {
            $read = json_decode(Rows::text($row['changes']), true, flags: \JSON_THROW_ON_ERROR);
            if (!\is_array($read)) {
                throw new \LogicException('A changed record keeps the list of its cells changed.');
            }
            $changes = [];
            foreach ($read as $change) {
                if (!\is_array($change) || !\is_string($change['column'] ?? null) || !\is_string($change['before'] ?? null) || !\is_string($change['after'] ?? null)) {
                    throw new \LogicException('A changed cell names its column, and what it held before and after.');
                }
                $changes[] = ['column' => $change['column'], 'before' => $change['before'], 'after' => $change['after']];
            }
            $found = json_decode(Rows::text($row['identity']), true, flags: \JSON_THROW_ON_ERROR);
            if (!\is_array($found)) {
                throw new \LogicException('A changed record keeps the cells it was found again by.');
            }
            $identity = [];
            foreach ($found as $column => $cell) {
                if (!\is_string($column) || !\is_string($cell)) {
                    throw new \LogicException('A changed record keeps the cells it was found again by, by column.');
                }
                $identity[$column] = $cell;
            }
            $changed[Rows::text($row['table_name'])][] = ['id' => Uuid::fromString(Rows::text($row['record_id'])), 'identity' => $identity, 'changes' => $changes];
        }

        return $changed;
    }
}
