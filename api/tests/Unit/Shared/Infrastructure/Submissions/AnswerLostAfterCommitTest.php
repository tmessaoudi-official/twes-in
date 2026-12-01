<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Submissions;

use App\Shared\Infrastructure\Doctrine\CommittedWork;
use App\Shared\Infrastructure\Submissions\AnswerLostAfterCommit;
use App\Shared\Infrastructure\Submissions\ClaimedSubmission;
use App\Shared\Infrastructure\Submissions\HeldClaim;
use App\Shared\Infrastructure\Submissions\SubmissionClaims;
use App\Shared\Infrastructure\Submissions\Submissions;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A write whose work committed and whose answer then failed is said as made, its answer lost, never as a server error
 * a person or a screen would send again: only that. A read, an answer the API chose, a failure before anything was made,
 * a refusal, and the error page's own request inside the person's keep the answer they have. Made is the request's own
 * work: a key held and never marked done, or a commit followed by a unit that never ended, is not.
 */
#[CoversClass(AnswerLostAfterCommit::class)]
final class AnswerLostAfterCommitTest extends TestCase
{
    /** @var AbstractLogger&object{levels: list<string>} */
    private AbstractLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->levels[] = \is_string($level) ? $level : get_debug_type($level);
            }
        };
    }

    public function testAServerErrorThrownOnceTheWorkCommittedIsSaidMadeItsAnswerLost(): void
    {
        $response = new Response('{"title":"An error occurred","detail":"SQLSTATE[57P01] on db.internal"}', 500, ['Content-Type' => 'application/problem+json', 'Retry-After' => '5', 'X-Live-Changes' => '[]']);

        $answered = $this->answer('POST', $response);

        self::assertSame($response, $answered, 'changed in place: a later listener failing on it leaves the kernel the response it held');
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertFalse($response->headers->has('Retry-After'), 'nothing tells the screen to send it again');
        self::assertSame('[]', $response->headers->get('X-Live-Changes'), 'what it changed is still named');
        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);
        self::assertSame(Submissions::UNANSWERED, $body['type']);
        self::assertSame(409, $body['status']);
        self::assertStringNotContainsString('db.internal', (string) $response->getContent());
        self::assertSame(['error'], $this->logger->levels, 'the operator reads that a made write lost its answer');
    }

    /** @return iterable<string, array{string, int, bool, list<'begin'|'commit'|'rollBack'>, bool, int}> method, status, thrown, units, key held, request type */
    public static function kept(): iterable
    {
        $committed = ['begin', 'commit'];
        yield 'a read' => ['GET', 500, true, $committed, false, HttpKernelInterface::MAIN_REQUEST];
        yield 'a server error the API returned, not thrown' => ['POST', 503, false, $committed, false, HttpKernelInterface::MAIN_REQUEST];
        yield 'a failure before anything committed' => ['POST', 500, true, [], false, HttpKernelInterface::MAIN_REQUEST];
        yield 'a record kept apart, then the work failed in a unit of its own' => ['POST', 500, true, ['begin', 'commit', 'begin', 'rollBack'], false, HttpKernelInterface::MAIN_REQUEST];
        yield 'a record kept apart, then the work stopped inside its unit' => ['POST', 500, true, ['begin', 'commit', 'begin'], false, HttpKernelInterface::MAIN_REQUEST];
        yield 'a key held whose work never committed, a record kept apart before it' => ['POST', 500, true, $committed, true, HttpKernelInterface::MAIN_REQUEST];
        yield 'a refusal after the work' => ['PUT', 422, true, $committed, false, HttpKernelInterface::MAIN_REQUEST];
        yield 'the error page\'s own request, carrying the person\'s attributes' => ['POST', 500, true, $committed, false, HttpKernelInterface::SUB_REQUEST];
    }

    /** @param list<'begin'|'commit'|'rollBack'> $units */
    #[DataProvider('kept')]
    public function testAnyOtherAnswerIsKeptAsItIs(string $method, int $status, bool $thrown, array $units, bool $held, int $type): void
    {
        $response = new Response('{"detail":"as it was"}', $status);

        $this->answer($method, $response, $thrown, $units, $held, $type);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame('{"detail":"as it was"}', $response->getContent());
        self::assertSame([], $this->logger->levels);
    }

    /** @param list<'begin'|'commit'|'rollBack'> $units */
    private function answer(string $method, Response $response, bool $thrown = true, array $units = ['begin', 'commit'], bool $held = false, int $type = HttpKernelInterface::MAIN_REQUEST): Response
    {
        $work = new CommittedWork();
        foreach ($units as $unit) {
            match ($unit) {
                'begin' => $work->begin(),
                'commit' => $work->commit(),
                'rollBack' => $work->rollBack(),
            };
        }
        // Never connected: a claim held here is marked done by no unit, so nothing asks the database.
        $claimed = new ClaimedSubmission(new SubmissionClaims(DriverManager::getConnection(['driver' => 'pdo_pgsql'])));
        if ($held) {
            $claimed->hold(new HeldClaim(Uuid::v7(), Uuid::v7(), Uuid::v7()));
        }
        $listener = new AnswerLostAfterCommit($work, $claimed, $this->logger);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/api/companies/c/invoices/i/issue', $method);
        if ($thrown) {
            // Marked on the person's own request: the error page's request inside it may carry the same attributes.
            $listener->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('The database went away.')));
        }
        $event = new ResponseEvent($kernel, $request, $type, $response);
        $listener->onResponse($event);

        return $event->getResponse();
    }
}
