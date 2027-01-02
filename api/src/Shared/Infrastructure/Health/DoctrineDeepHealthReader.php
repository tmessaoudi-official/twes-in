<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads the queue from Messenger's own table, the disk under the stored files, and the archiver from PostgreSQL's
 * statistics. Each read is a count or a timestamp: nothing a record holds leaves the server.
 */
final readonly class DoctrineDeepHealthReader implements DeepHealthReader
{
    public function __construct(
        private Connection $connection,
        #[Autowire('%app.files.directory%')] private string $filesDirectory,
        #[Autowire('%kernel.project_dir%')] private string $projectDirectory,
        /** Set by compose.backup.yaml, the layer that ships the write-ahead log off-site. */
        #[Autowire(env: 'bool:BACKUP_EXPECTED')] private bool $backupExpected,
        #[Autowire('%app.health.start_steps_directory%')] private string $startStepsDirectory,
        #[Autowire(param: HealthBounds::BEHIND_A_JOB_SECONDS)] private int $behindAJobLimit,
    ) {
    }

    public function read(): HealthReadings
    {
        return new HealthReadings($this->failedMessages(), $this->oldestWaitingSeconds(), $this->diskFree(), $this->archiving(), $this->failedStartSteps());
    }

    /**
     * The start steps this container's start could not run (infra/api/docker-entrypoint.sh keeps each as
     * <step>.failed): their names alone, what they said stays in the file and the container's log.
     *
     * @return list<string>
     */
    private function failedStartSteps(): array
    {
        $marks = glob($this->startStepsDirectory.'/*.failed');
        if (false === $marks) {
            throw new \RuntimeException(\sprintf('The start steps under %s cannot be listed.', $this->startStepsDirectory));
        }
        $names = \array_map(static fn (string $mark): string => basename($mark, '.failed'), $marks);
        sort($names);

        return $names;
    }

    private function failedMessages(): int
    {
        return self::integer($this->connection->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'failed'"));
    }

    /**
     * Messenger writes its timestamps in UTC; a retry scheduled for later is not waiting yet, nor is one being handled. An
     * import or a demo's build runs for minutes, one at a time: one behind another waits its turn while the consumer still
     * holds that one, and up to the operator's limit, past which a job that never ends is holding the queue. It says so
     * every thirty seconds, and a job's work being one transaction, what it says there is seen here by the row it locks
     * alone. A consumer silent past the transports' `redeliver_timeout`, and locking nothing, holds nothing.
     */
    private function oldestWaitingSeconds(): ?int
    {
        // The rows it passes over are the answer, so their lock lives no longer than the statement: a transaction of its own.
        $age = $this->connection->transactional(fn (Connection $connection): mixed => $connection->fetchOne(<<<'SQL'
            WITH unlocked AS MATERIALIZED (
                SELECT id FROM messenger_messages WHERE queue_name IN ('imports', 'demo') AND delivered_at IS NOT NULL FOR SHARE SKIP LOCKED
            )
            -- database-clock: Messenger stamps available_at with the wall clock, and a health check measures real waiting
            SELECT floor(extract(epoch FROM (now() AT TIME ZONE 'UTC') - min(available_at)))
            FROM messenger_messages waiting
            -- database-clock: the same wall clock, so a retry scheduled for later is not counted as waiting
            WHERE queue_name <> 'failed' AND delivered_at IS NULL AND available_at <= now() AT TIME ZONE 'UTC'
                AND NOT (
                    queue_name IN ('imports', 'demo')
                    -- database-clock: the same wall clock again
                    AND available_at >= now() AT TIME ZONE 'UTC' - make_interval(secs => :turn)
                    AND EXISTS (
                        SELECT 1 FROM messenger_messages held
                        WHERE held.queue_name = waiting.queue_name AND held.delivered_at IS NOT NULL
                            -- database-clock: the consumer stamps the message it holds with the wall clock
                            AND (held.delivered_at > now() AT TIME ZONE 'UTC' - interval '120 seconds' OR held.id NOT IN (SELECT id FROM unlocked))
                    )
                )
            SQL, ['turn' => $this->behindAJobLimit]));

        return null === $age ? null : self::integer($age);
    }

    /** Stored in a bucket instead (FILES_STORAGE=s3), the files leave no directory: the API's own disk is read then. */
    private function diskFree(): float
    {
        $path = is_dir($this->filesDirectory) ? $this->filesDirectory : $this->projectDirectory;
        $free = disk_free_space($path);
        $total = disk_total_space($path);
        if (false === $free || false === $total || $total <= 0) {
            throw new \RuntimeException(\sprintf('The disk under %s cannot be measured.', $path));
        }

        return round($free / $total, 3);
    }

    private function archiving(): Archiving
    {
        if (!$this->backupExpected) {
            return Archiving::NotExpected;
        }
        if ('off' === $this->connection->fetchOne("SELECT current_setting('archive_mode')")) {
            return Archiving::Off;
        }
        $state = $this->connection->fetchAssociative(<<<'SQL'
            SELECT archived_count > 0 AS archived,
                   last_failed_time IS NOT NULL AND (last_archived_time IS NULL OR last_failed_time > last_archived_time) AS failing
            FROM pg_stat_archiver
            SQL);
        if (false === $state) {
            throw new \RuntimeException('pg_stat_archiver answered no row.');
        }
        if (true === $state['failing']) {
            return Archiving::Failing;
        }

        return true === $state['archived'] ? Archiving::Working : Archiving::NeverArchived;
    }

    private static function integer(mixed $value): int
    {
        if (\is_int($value)) {
            return $value;
        }
        if (\is_string($value) && 1 === preg_match('/^-?\d+$/D', $value)) {
            return (int) $value;
        }

        throw new \UnexpectedValueException(\sprintf('A whole number was expected from the database, got %s.', get_debug_type($value)));
    }
}
