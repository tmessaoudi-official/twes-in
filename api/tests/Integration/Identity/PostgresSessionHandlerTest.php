<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Infrastructure\Session\PostgresSessionHandler;
use App\Tenancy\Infrastructure\Session\SessionCompanyProofs;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\Uuid;

/**
 * The session table against the real PostgreSQL (the other tests run on a mock session storage). A request that only
 * reads neither waits for the session's lock nor writes what it holds, so one person's slow page no longer queues
 * their other requests; the row's expiry is the idle limit, pushed forward by a read at most once a minute.
 */
final class PostgresSessionHandlerTest extends KernelTestCase
{
    private const int IDLE = 1800;

    /** A demo's own idle limit, longer than the application's. */
    private const int DEMO = 7200;

    /** @var list<string> */
    private array $ids = [];

    /** @var list<int> the server processes serving the session connections other cases left open */
    private array $others = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->others = $this->namedBackends();
    }

    protected function tearDown(): void
    {
        $pdo = $this->connection();
        foreach ($this->ids as $id) {
            $pdo->prepare('DELETE FROM sessions WHERE sess_id = ?')->execute([$id]);
        }
        parent::tearDown();
    }

    public function testAChangeIsWrittenWithTheIdleLimitAsItsExpiry(): void
    {
        $id = $this->id();

        $this->save($id, 'company|s:1:"A";', 'POST');

        [$data, $expiry] = $this->row($id);
        self::assertSame('company|s:1:"A";', $data);
        self::assertEqualsWithDelta(time() + self::IDLE, $expiry, 5, 'the idle limit, not the absolute one');
    }

    public function testAReadDoesNotWaitForTheLockAChangeHolds(): void
    {
        $id = $this->id();
        $this->save($id, 'company|s:1:"A";', 'POST');
        $changing = $this->handler('POST', $this->connection());
        $changing->open('', 'twes_session');
        $changing->read($id);

        // A second connection, which gives up after two seconds instead of waiting for ever if it were made to lock.
        $reading = $this->handler('GET', $this->connection("SET lock_timeout = '2s'"));
        $reading->open('', 'twes_session');
        $started = microtime(true);
        $read = $reading->read($id);

        self::assertSame('company|s:1:"A";', $read);
        self::assertLessThan(1.0, microtime(true) - $started);
        $reading->close();
        $changing->close();
    }

    public function testAReadNeverWritesWhatTheSessionHolds(): void
    {
        $id = $this->id();
        $this->save($id, 'company|s:1:"A";', 'POST');

        $this->save($id, 'company|s:1:"B";', 'GET');

        self::assertSame('company|s:1:"A";', $this->row($id)[0]);
    }

    /**
     * Someone who only reads is working: a request that uses what the session proves keeps that use, or a proof would end
     * thirty minutes after the last change however much is read meanwhile. The use is kept once a minute at most.
     */
    public function testAReadKeepsTheUseOfACompanysProof(): void
    {
        $id = $this->id();
        $company = Uuid::v7();
        $proved = new \DateTimeImmutable('@1800000000');
        $this->request('POST', $id, static fn (SessionCompanyProofs $proofs) => $proofs->proved($company, $proved));

        $this->request('GET', $id, static fn (SessionCompanyProofs $proofs) => $proofs->used($company, $proved->modify('+29 minutes')));
        $version = $this->version($id);
        $held = $this->request('GET', $id, static fn (SessionCompanyProofs $proofs): ?array => $proofs->of($company));

        self::assertEquals(['proved' => $proved, 'used' => $proved->modify('+29 minutes')], $held);
        self::assertSame($version, $this->version($id), 'a read using nothing new writes nothing');
    }

    /** A read that began before a change ended never puts back what the change replaced: its use is let go instead. */
    public function testAReadsUseNeverUndoesAChangeMadeMeanwhile(): void
    {
        $id = $this->id();
        $company = Uuid::v7();
        $other = Uuid::v7();
        $at = new \DateTimeImmutable('@1800000000');
        $this->request('POST', $id, static fn (SessionCompanyProofs $proofs) => $proofs->proved($company, $at));

        $this->request('GET', $id, function (SessionCompanyProofs $proofs) use ($id, $company, $other, $at): void {
            $this->request('POST', $id, static function (SessionCompanyProofs $proofs) use ($company, $other, $at): void {
                $proofs->forget($company);
                $proofs->proved($other, $at);
            });
            $proofs->used($company, $at->modify('+5 minutes'));
        });

        $held = $this->request('GET', $id, static fn (SessionCompanyProofs $proofs): array => $proofs->companies());
        self::assertEquals([$other], $held);
    }

    public function testAReadPushesTheExpiryForwardAtMostOnceAMinute(): void
    {
        $id = $this->id();
        $this->save($id, 'company|s:1:"A";', 'POST');
        $this->connection()->prepare('UPDATE sessions SET sess_lifetime = ? WHERE sess_id = ?')->execute([time() + self::IDLE - 120, $id]);

        foreach (['write', 'updateTimestamp'] as $how) {
            $this->connection()->prepare('UPDATE sessions SET sess_lifetime = ? WHERE sess_id = ?')->execute([time() + self::IDLE - 120, $id]);
            $this->save($id, 'company|s:1:"A";', 'GET', $how);
            self::assertEqualsWithDelta(time() + self::IDLE, $this->row($id)[1], 5, $how.' pushes a stale expiry forward');

            $version = $this->version($id);
            $this->save($id, 'company|s:1:"A";', 'GET', $how);
            self::assertSame($version, $this->version($id), $how.' writes nothing a minute after the last push');
        }
    }

    public function testASessionCarryingAnIdleLimitOfItsOwnIsKeptThatLong(): void
    {
        $id = $this->id();

        $this->save($id, 'company|s:1:"A";', 'POST', limit: self::DEMO);
        self::assertEqualsWithDelta(time() + self::DEMO, $this->row($id)[1], 5, 'a change writes the session\'s own limit');

        foreach (['write', 'updateTimestamp'] as $how) {
            $this->connection()->prepare('UPDATE sessions SET sess_lifetime = ? WHERE sess_id = ?')->execute([time() + self::DEMO - 120, $id]);
            $this->save($id, 'company|s:1:"A";', 'GET', $how, self::DEMO);
            self::assertEqualsWithDelta(time() + self::DEMO, $this->row($id)[1], 5, $how.' pushes the expiry forward by the session\'s own limit');

            $version = $this->version($id);
            $this->save($id, 'company|s:1:"A";', 'GET', $how, self::DEMO);
            self::assertSame($version, $this->version($id), $how.' writes nothing a minute after the last push');
        }
    }

    public function testAReadPastTheIdleLimitFindsNoSession(): void
    {
        $id = $this->id();
        $this->save($id, 'company|s:1:"A";', 'POST');
        $this->connection()->prepare('UPDATE sessions SET sess_lifetime = ? WHERE sess_id = ?')->execute([time() - 1, $id]);

        $reading = $this->handler('GET', $this->connection());
        $reading->open('', 'twes_session');

        self::assertSame('', $reading->read($id));
        $reading->close();
    }

    public function testEndingASessionOnARequestThatOnlyReadsStillDeletesIt(): void
    {
        $id = $this->id();
        $this->save($id, 'company|s:1:"A";', 'POST');

        $reading = $this->handler('GET', $this->connection());
        $reading->open('', 'twes_session');
        $reading->read($id);
        $reading->destroy($id);
        $reading->close();

        self::assertSame([], $this->rows($id));
    }

    /**
     * In worker mode the handler outlives the request, and so would its connection. It is dropped when it has been idle
     * as long as Doctrine lets its own connection be (DoctrineBundle's idle_connection_ttl, 600 seconds), so a
     * connection the server or a network timeout has closed meanwhile is not the one the next session runs on.
     */
    public function testAConnectionIdleAsLongAsDoctrineAllowsIsReplacedAtTheNextSession(): void
    {
        $id = $this->id();
        $this->save($id, 'company|s:1:"A";', 'POST');
        // Another case's handler: its kernel is collected when PHP chooses, and it holds its connection until then.
        $elsewhere = new PostgresSessionHandler($this->url(), $this->requests('GET'), self::IDLE, new MockClock());
        $this->cycle($elsewhere, $id);
        $this->others = $this->namedBackends();
        $clock = new MockClock();
        $handler = new PostgresSessionHandler($this->url(), $this->requests('GET'), self::IDLE, $clock);

        $this->cycle($handler, $id);
        $first = $this->sessionBackends();
        self::assertCount(1, $first, 'the handler names its connection');

        $clock->sleep(599);
        $this->cycle($handler, $id);
        self::assertSame($first, $this->sessionBackends(), 'kept while it is in use');

        $clock->sleep(600);
        $this->cycle($handler, $id);
        $replaced = $this->sessionBackends();
        self::assertCount(1, $replaced, 'the idle one is closed, not left beside the new one');
        self::assertNotSame($first, $replaced);
    }

    /**
     * A database restarted while the worker lives (an upgrade, a password rotated, a crash) ends the handler's
     * connection with no idle time behind it: the next session opens a new one instead of failing on the dead one.
     */
    public function testAConnectionTheServerEndedIsReplacedAtTheNextSession(): void
    {
        $id = $this->id();
        $this->save($id, 'company|s:1:"A";', 'POST');
        $handler = new PostgresSessionHandler($this->url(), $this->requests('POST'), self::IDLE, new MockClock());

        $this->cycle($handler, $id);
        [$first] = $this->sessionBackends();
        $this->connection()->prepare('SELECT pg_terminate_backend(?)')->execute([$first]);

        $this->cycle($handler, $id);
        $replaced = $this->sessionBackends();
        self::assertCount(1, $replaced);
        self::assertNotSame([$first], $replaced);
    }

    private function cycle(PostgresSessionHandler $handler, string $id): void
    {
        $handler->open('', 'twes_session');
        self::assertSame('company|s:1:"A";', $handler->read($id));
        $handler->close();
    }

    /** @return list<int> the server processes serving this case's session connections, polled until a closed one has gone */
    private function sessionBackends(): array
    {
        foreach (range(1, 20) as $attempt) {
            $pids = array_values(array_diff($this->namedBackends(), $this->others));
            if (\count($pids) <= 1) {
                break;
            }
            usleep(50_000);
        }

        return $pids;
    }

    /** @return list<int> the server processes serving a session connection, whoever opened it */
    private function namedBackends(): array
    {
        $statement = $this->connection()->prepare("SELECT pid FROM pg_stat_activity WHERE application_name = 'twes-session' AND datname = current_database() ORDER BY pid");
        $statement->execute();
        $pids = [];
        foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $pid) {
            self::assertIsInt($pid);
            $pids[] = $pid;
        }

        return $pids;
    }

    private function url(): string
    {
        $params = static::getContainer()->get(Connection::class)->getParams();

        return \sprintf('postgresql://%s:%s@%s:%s/%s', ...\array_map(
            static fn (string $key): string => (string) (\is_scalar($params[$key] ?? null) ? $params[$key] : ''),
            ['user', 'password', 'host', 'port', 'dbname'],
        ));
    }

    /** A request whose started session carries `$limit` as its own idle limit, when one is given. */
    private function requests(string $method, ?int $limit = null): RequestStack
    {
        $request = Request::create('/api/anything', $method);
        if (null !== $limit) {
            $session = new Session(new MockArraySessionStorage());
            $session->set(PostgresSessionHandler::IDLE_LIMIT, $limit);
            $request->setSession($session);
        }
        $requests = new RequestStack();
        $requests->push($request);

        return $requests;
    }

    /**
     * One request through the handler as PHP runs it: the session read from its row, then written back when it changed.
     *
     * @template T
     *
     * @param \Closure(SessionCompanyProofs): T $work
     *
     * @return T
     */
    private function request(string $method, string $id, \Closure $work): mixed
    {
        $requests = $this->requests($method);
        $handler = new PostgresSessionHandler($this->connection(), $requests, self::IDLE, new MockClock());
        $handler->open('', 'twes_session');
        $read = (string) $handler->read($id);
        $attributes = '' === $read ? [] : unserialize($read, ['allowed_classes' => false]);
        self::assertIsArray($attributes);
        $session = new Session(new MockArraySessionStorage());
        foreach ($attributes as $name => $value) {
            $session->set((string) $name, $value);
        }
        $requests->getMainRequest()?->setSession($session);

        $answer = $work(new SessionCompanyProofs($requests));

        $written = serialize($session->all());
        $written === $read ? $handler->updateTimestamp($id, $written) : $handler->write($id, $written);
        $handler->close();

        return $answer;
    }

    private function save(string $id, string $data, string $method, string $how = 'write', ?int $limit = null): void
    {
        $handler = $this->handler($method, $this->connection(), $limit);
        $handler->open('', 'twes_session');
        $handler->read($id);
        'write' === $how ? $handler->write($id, $data) : $handler->updateTimestamp($id, $data);
        $handler->close();
    }

    private function handler(string $method, \PDO $pdo, ?int $limit = null): PostgresSessionHandler
    {
        return new PostgresSessionHandler($pdo, $this->requests($method, $limit), self::IDLE, new MockClock());
    }

    /** A connection of its own to the test database, as the handler keeps its own beside Doctrine's. */
    private function connection(?string $setUp = null): \PDO
    {
        $params = static::getContainer()->get(Connection::class)->getParams();
        $text = static function (string $key) use ($params): string {
            $value = $params[$key] ?? null;
            self::assertTrue(\is_string($value) || \is_int($value), $key);

            return (string) $value;
        };
        $pdo = new \PDO(
            \sprintf('pgsql:host=%s;port=%s;dbname=%s', $text('host'), $text('port'), $text('dbname')),
            $text('user'),
            $text('password'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        if (null !== $setUp) {
            $pdo->exec($setUp);
        }

        return $pdo;
    }

    private function id(): string
    {
        return $this->ids[] = bin2hex(random_bytes(16));
    }

    /** @return array{0: string, 1: int} */
    private function row(string $id): array
    {
        $rows = $this->rows($id);
        self::assertCount(1, $rows);

        return $rows[0];
    }

    /** @return list<array{0: string, 1: int}> */
    private function rows(string $id): array
    {
        $statement = $this->connection()->prepare('SELECT sess_data, sess_lifetime FROM sessions WHERE sess_id = ?');
        $statement->execute([$id]);
        $rows = [];
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as $row) {
            self::assertIsArray($row);
            [$data, $expiry] = $row;
            $data = \is_resource($data) ? stream_get_contents($data) : $data;
            self::assertIsString($data);
            self::assertIsInt($expiry);
            $rows[] = [$data, $expiry];
        }

        return $rows;
    }

    /** The row's version: PostgreSQL writes a new one for every UPDATE that touches it. */
    private function version(string $id): string
    {
        $statement = $this->connection()->prepare('SELECT xmin::text FROM sessions WHERE sess_id = ?');
        $statement->execute([$id]);

        return (string) $statement->fetchColumn();
    }
}
