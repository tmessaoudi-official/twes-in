<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Doctrine;

use App\ImportExport\Domain\Exception\ImportJobFileGone;
use App\ImportExport\Domain\Model\ImportJob;
use App\ImportExport\Domain\Repository\ImportJobRepository;
use App\ImportExport\Domain\ValueObject\ImportJobKind;
use App\ImportExport\Domain\ValueObject\ImportJobStatus;
use App\Shared\Infrastructure\Doctrine\Rows;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A job's own row through Doctrine, its file's bytes and every change of state through DBAL: the worker writes a job's
 * end beside an import whose entities it has just let go, and reading where a job stands never loads its file.
 */
final readonly class DoctrineImportJobRepository implements ImportJobRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function add(ImportJob $job, ?string $bytes): void
    {
        $this->entityManager->persist($job);
        // The job's row first, which its file's names.
        $this->entityManager->flush();
        if (null === $bytes) {
            return;
        }
        $this->entityManager->getConnection()->insert(
            'import_job_file',
            ['job_id' => $job->getId()->toRfc4122(), 'company_id' => $job->getCompany()->getId()->toRfc4122(), 'bytes' => $bytes],
            ['job_id' => ParameterType::STRING, 'company_id' => ParameterType::STRING, 'bytes' => ParameterType::LARGE_OBJECT],
        );
    }

    public function ofIdFor(Uuid $companyId, Uuid $id, Uuid $accountId): ?ImportJob
    {
        /** @var ImportJob|null $job */
        $job = $this->entityManager->createQueryBuilder()
            ->select('j')
            ->from(ImportJob::class, 'j')
            ->where('j.id = :id')
            ->andWhere('j.company = :company')
            ->andWhere('j.accountId = :account')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('account', $accountId, 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $job;
    }

    public function liveFor(Uuid $companyId, Uuid $accountId, ImportJobKind $kind, Uuid $targetId): ?ImportJob
    {
        /** @var ImportJob|null $job */
        $job = $this->entityManager->createQueryBuilder()
            ->select('j')
            ->from(ImportJob::class, 'j')
            ->where('j.company = :company')
            ->andWhere('j.accountId = :account')
            ->andWhere('j.kind = :kind')
            ->andWhere('j.targetId = :target')
            ->andWhere('j.status IN (:live)')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('account', $accountId, 'uuid')
            ->setParameter('kind', $kind->value)
            ->setParameter('target', $targetId, 'uuid')
            ->setParameter('live', [ImportJobStatus::Queued->value, ImportJobStatus::Running->value])
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $job;
    }

    public function ofId(Uuid $id): ?ImportJob
    {
        return $this->entityManager->find(ImportJob::class, $id);
    }

    public function claim(Uuid $id): bool
    {
        return 1 === (int) $this->entityManager->getConnection()->executeStatement(
            'UPDATE import_job SET status = :running WHERE id = :id AND status = :queued',
            ['running' => ImportJobStatus::Running->value, 'id' => $id->toRfc4122(), 'queued' => ImportJobStatus::Queued->value],
        );
    }

    public function bytesOf(Uuid $id): string
    {
        $bytes = $this->entityManager->getConnection()->fetchOne('SELECT bytes FROM import_job_file WHERE job_id = :id', ['id' => $id->toRfc4122()]);
        if (false === $bytes) {
            throw new ImportJobFileGone(\sprintf('The import job %s keeps no file.', $id->toRfc4122()));
        }
        // PostgreSQL's driver hands a bytea over as a stream.
        if (\is_resource($bytes)) {
            $bytes = stream_get_contents($bytes);
        }

        return Rows::text($bytes);
    }

    public function end(Uuid $id, ImportJobStatus $status, ?string $reason, ?array $report, ?array $effects, \DateTimeImmutable $at, ?string $made = null): void
    {
        if (!$status->ended()) {
            throw new \LogicException('A job ends as done, refused, waiting for a proof or failed.');
        }
        $connection = $this->entityManager->getConnection();
        $ended = $connection->executeStatement(
            'UPDATE import_job SET status = :status, reason = :reason, report = :report, effects = :effects, ended_at = :at WHERE id = :id AND status IN (:queued, :running)',
            [
                'status' => $status->value,
                'reason' => $reason,
                'report' => null === $report ? null : json_encode($report, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION),
                'effects' => null === $effects || [] === $effects ? null : json_encode($effects, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
                'at' => $at,
                'id' => $id->toRfc4122(),
                'queued' => ImportJobStatus::Queued->value,
                'running' => ImportJobStatus::Running->value,
            ],
            ['at' => 'datetime_immutable'],
        );
        // An end that ended nothing, a second delivery's or a worker's that found the job taken, leaves what the job
        // keeps: the file another end made stays for its person to fetch.
        if (1 !== (int) $ended) {
            return;
        }
        $connection->executeStatement('DELETE FROM import_job_file WHERE job_id = :id', ['id' => $id->toRfc4122()]);
        // A list's file is kept where a file sent was, for its person to fetch.
        if (null !== $made) {
            $connection->executeStatement(
                'INSERT INTO import_job_file (job_id, company_id, bytes) SELECT id, company_id, :bytes FROM import_job WHERE id = :id',
                ['id' => $id->toRfc4122(), 'bytes' => $made],
                ['id' => ParameterType::STRING, 'bytes' => ParameterType::LARGE_OBJECT],
            );
        }
    }

    public function forgetSentBefore(\DateTimeImmutable $before): int
    {
        return (int) $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM import_job WHERE created_at < :before',
            ['before' => $before],
            ['before' => 'datetime_immutable'],
        );
    }
}
