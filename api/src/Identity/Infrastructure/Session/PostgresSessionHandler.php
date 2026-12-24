<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Session;

use App\Shared\Infrastructure\Session\SessionUse;
use Doctrine\DBAL\Tools\DsnParser;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * Sessions live in the "sessions" table of the application database (migration Version20260909000000 owns the DDL;
 * Doctrine's schema_filter hides the table from diffs), on a connection of their own, as Symfony's handler expects:
 * session writes happen after the response and must not ride on Doctrine's transaction.
 *
 * A request that can change the session (sign-in, a company switch, a second factor) takes the session's advisory
 * lock, so two such requests cannot overwrite each other. A request that only reads (GET, HEAD, OPTIONS) changes
 * nothing the session holds, so it neither waits for that lock nor writes the session back: one slow page no longer
 * queues everything else the same person asks for, and a read is not a write. One thing a read does keep: the moment
 * it used a proof held for as long as it is used (SessionUse), written only over the very session it read, so it never
 * undoes a change made meanwhile.
 *
 * The row's expiry is the idle limit: every write sets it to now plus the idle time, a read pushes it forward at most
 * once a minute, and PdoSessionHandler reads a row past its expiry as no session at all. A session may carry an idle
 * limit of its own under IDLE_LIMIT, set by whoever signs it in: a demo's visitor may step away longer than a real
 * account stays signed in. The absolute limit is the session's creation time, checked by SessionTimeoutListener.
 *
 * In FrankenPHP's worker mode this handler, and the connection it opens, outlive the request. A connection idle as long as
 * Doctrine lets its own be (DoctrineBundle's idle_connection_ttl) is dropped at the next session's start, so one the
 * server or the network closed meanwhile is not the one the session runs on, and so is one that no longer answers. It
 * is named in pg_stat_activity.
 */
final class PostgresSessionHandler implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface
{
    /** The session attribute holding the session's own idle limit, in seconds, where it is not the application's. */
    public const string IDLE_LIMIT = '_twes_idle_limit';

    /** How long a read may leave the expiry behind before it pushes it forward: the idle limit's precision. */
    private const int REFRESH_AFTER = 60;

    /** DoctrineBundle's default idle_connection_ttl, which the application's own connection runs under. */
    private const int CONNECTION_IDLE_TTL = 600;

    private ?\PDO $pdo = null;
    private ?PdoSessionHandler $locking = null;
    private ?PdoSessionHandler $reading = null;
    private ?PdoSessionHandler $current = null;
    private bool $onlyReads = false;
    /** What a request that only reads found, none before it has read. */
    private ?string $found = null;
    private int $lastUsed = 0;

    public function __construct(
        #[Autowire(env: 'DATABASE_URL')] #[\SensitiveParameter] private readonly \PDO|string $connection,
        private readonly RequestStack $requests,
        #[Autowire(param: 'app.session.idle_ttl')] private readonly int $idleTtl,
        private readonly ClockInterface $clock,
    ) {
    }

    public function open(string $path, string $name): bool
    {
        // Chosen once for the whole session cycle: the lock is taken at the first read, which strict mode makes
        // validateId(), and released at close(), so every call in between must reach the same handler.
        $this->dropIdleConnection();
        $request = $this->requests->getMainRequest();
        $this->onlyReads = null !== $request && $request->isMethodSafe();
        $this->found = null;
        $this->current = $this->onlyReads ? $this->reading() : $this->locking();

        return $this->current->open($path, $name);
    }

    public function close(): bool
    {
        $closed = $this->current?->close() ?? true;
        $this->current = null;

        return $closed;
    }

    public function read(#[\SensitiveParameter] string $id): string|false
    {
        $data = $this->current()->read($id);
        $this->found = $this->onlyReads && false !== $data ? $data : null;

        return $data;
    }

    /**
     * A new session's id, made as PHP makes one and as Symfony's handlers do. PHP itself asks Symfony's proxy, which
     * wraps this handler, so this one answers only what PHP 8.6 requires a session handler to declare; it opens nothing.
     */
    public function create_sid(): string
    {
        return session_create_id() ?: throw new \RuntimeException('Unable to create a session ID.');
    }

    public function validateId(#[\SensitiveParameter] string $id): bool
    {
        return $this->current()->validateId($id);
    }

    public function write(#[\SensitiveParameter] string $id, string $data): bool
    {
        if (!$this->onlyReads) {
            return $this->current()->write($id, $data);
        }
        $this->keepUse($id, $data);

        return $this->refresh($id);
    }

    public function updateTimestamp(#[\SensitiveParameter] string $id, string $data): bool
    {
        return $this->onlyReads ? $this->refresh($id) : $this->current()->updateTimestamp($id, $data);
    }

    /** Ending a session is a write even a read may make: the absolute limit, a row found expired. */
    public function destroy(#[\SensitiveParameter] string $id): bool
    {
        return $this->current()->destroy($id);
    }

    public function gc(int $max_lifetime): int|false
    {
        return $this->current()->gc($max_lifetime);
    }

    /**
     * Keeps the use a request that only reads noted, unless the session changed since it was read: the next read notes
     * its own. It waits for no lock but the row's, held for the time of one write.
     */
    private function keepUse(string $id, string $data): void
    {
        if (null === $this->found || '' === $this->found || !SessionUse::isNoted($this->requests)) {
            return;
        }
        $statement = $this->pdo()->prepare('UPDATE sessions SET sess_data = :data WHERE sess_id = :id AND sess_data = :found');
        $statement->bindValue('data', $data, \PDO::PARAM_LOB);
        $statement->bindValue('id', $id);
        $statement->bindValue('found', $this->found, \PDO::PARAM_LOB);
        $statement->execute();
    }

    /** Pushes the expiry forward, writing nothing when the last push is less than a minute old. */
    private function refresh(string $id): bool
    {
        $now = time(); // system-clock: PdoSessionHandler reads a row's expiry against its own time()
        $limit = $this->idleLimit();
        $this->pdo()->prepare('UPDATE sessions SET sess_lifetime = :expiry, sess_time = :now WHERE sess_id = :id AND sess_lifetime < :stale')
            ->execute(['expiry' => $now + $limit, 'now' => $now, 'id' => $id, 'stale' => $now + $limit - self::REFRESH_AFTER]);

        return true;
    }

    /**
     * The idle limit of the session being written: its own, or the application's. Asked only while the session is
     * written, when it is started; asked before, the session would start itself again from inside its own handler.
     */
    private function idleLimit(): int
    {
        $request = $this->requests->getMainRequest();
        $session = null !== $request && $request->hasSession() ? $request->getSession() : null;
        $limit = null !== $session && $session->isStarted() ? $session->get(self::IDLE_LIMIT) : null;

        return \is_int($limit) && $limit > 0 ? $limit : $this->idleTtl;
    }

    private function dropIdleConnection(): void
    {
        $now = $this->clock->now()->getTimestamp();
        if (null !== $this->pdo && ($now - $this->lastUsed >= self::CONNECTION_IDLE_TTL || !self::answers($this->pdo))) {
            $this->pdo = $this->locking = $this->reading = null;
        }
        $this->lastUsed = $now;
    }

    /**
     * Whether a connection kept from an earlier request still reaches the server: a database restarted meanwhile (an
     * upgrade, a rotated password, a crash) ends it with no idle time behind it, and every later query on it fails.
     */
    private static function answers(\PDO $pdo): bool
    {
        try {
            $pdo->query('SELECT 1');

            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    private function current(): PdoSessionHandler
    {
        return $this->current ?? throw new \LogicException('The session handler is used before it was opened.');
    }

    private function locking(): PdoSessionHandler
    {
        return $this->locking ??= new PdoSessionHandler($this->pdo(), ['lock_mode' => PdoSessionHandler::LOCK_ADVISORY, 'ttl' => $this->idleLimit(...)]);
    }

    private function reading(): PdoSessionHandler
    {
        return $this->reading ??= new PdoSessionHandler($this->pdo(), ['lock_mode' => PdoSessionHandler::LOCK_NONE, 'ttl' => $this->idleLimit(...)]);
    }

    /** One connection for both handlers, opened by the first session a process meets. */
    private function pdo(): \PDO
    {
        if ($this->connection instanceof \PDO) {
            return $this->connection;
        }
        if (null === $this->pdo) {
            $params = new DsnParser(['postgres' => 'pdo_pgsql', 'postgresql' => 'pdo_pgsql', 'pgsql' => 'pdo_pgsql'])->parse($this->connection);
            $this->pdo = new \PDO(
                \sprintf('pgsql:host=%s;port=%d;dbname=%s;application_name=twes-session', $params['host'] ?? 'localhost', $params['port'] ?? 5432, $params['dbname'] ?? ''),
                $params['user'] ?? null,
                $params['password'] ?? null,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
            );
        }

        return $this->pdo;
    }
}
