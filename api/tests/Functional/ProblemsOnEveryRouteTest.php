<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use ApiPlatform\Metadata\Exception\ProblemExceptionInterface;
use App\Shared\Infrastructure\ApiPlatform\Output\BusyProblem;
use App\Shared\Infrastructure\ApiPlatform\Output\DatabaseUnreachableProblem;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Shared\Infrastructure\ApiPlatform\Output\RecordChangedProblem;
use App\Shared\Infrastructure\ApiPlatform\Output\StorageFullProblem;
use App\Shared\Infrastructure\ApiPlatform\Output\Unavailable;
use App\Tests\Support\FailingAnswers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * A screen reads a problem by its type, whichever kind of route met it: a resource's, which API Platform answers, or a
 * plain controller's, whose errors are Symfony's own unless the problem is taken there too. Every problem of ours is
 * answered the same on both, with debug on, as development runs, and off, as a shop runs.
 */
final class ProblemsOnEveryRouteTest extends ApiTestCase
{
    private const string RESOURCE = '/api/companies/%s/settings?chain=presentation';
    private const string PLAIN = '/api/companies/%s/texts/fr';

    /** @return array<class-string<\Throwable>, \Closure(): (ProblemExceptionInterface&\Throwable)> each problem of ours, as it is thrown */
    private static function problems(): array
    {
        return [
            BusyProblem::class => static fn (): BusyProblem => new BusyProblem(),
            DatabaseUnreachableProblem::class => static fn (): DatabaseUnreachableProblem => new DatabaseUnreachableProblem(),
            RecordChangedProblem::class => static fn (): RecordChangedProblem => new RecordChangedProblem(),
            StorageFullProblem::class => static fn (): StorageFullProblem => new StorageFullProblem(),
            Unavailable::class => static fn (): Unavailable => new Unavailable('The PDF could not be made.', Unavailable::RENDERER),
        ];
    }

    /** @return iterable<string, array{class-string<\Throwable>, string, bool}> */
    public static function answers(): iterable
    {
        foreach (array_keys(self::problems()) as $class) {
            foreach (['a resource' => self::RESOURCE, 'a plain controller' => self::PLAIN] as $kind => $path) {
                foreach (['on' => true, 'off' => false] as $debug => $on) {
                    yield new \ReflectionClass($class)->getShortName()." on $kind, debug $debug" => [$class, $path, $on];
                }
            }
        }
    }

    /** @param class-string<\Throwable> $class */
    #[DataProvider('answers')]
    public function testAProblemIsAnsweredWithItsTypeWhateverTheRoute(string $class, string $path, bool $debug): void
    {
        $problem = self::problems()[$class]();
        $this->meeting($problem, $path, $debug);

        $response = $this->client->getResponse();
        self::assertSame($problem->getStatus(), $response->getStatusCode());
        self::assertStringStartsWith('application/problem+json', (string) $response->headers->get('Content-Type'));
        $answer = $this->json();
        self::assertSame($problem->getType(), $answer['type'] ?? null);
        self::assertSame($problem->getTitle(), $answer['title'] ?? null);
        self::assertSame($problem->getStatus(), $answer['status'] ?? null);
        self::assertSame($problem->getDetail(), $answer['detail'] ?? null, 'its words are written to be read, with debug off as well');
        self::assertArrayNotHasKey('class', $answer);
        if ($problem instanceof Unavailable || $problem instanceof BusyProblem || $problem instanceof DatabaseUnreachableProblem) {
            self::assertNotNull($response->headers->get('Retry-After'), 'when to send it again');
        }
    }

    /** A refusal names the field and the reason a screen translates, on a plain controller as on a resource. */
    public function testARefusalKeepsItsReasonsOnAPlainController(): void
    {
        $this->meeting(DomainRule::refused('value', 'Too long.', 'too_long'), self::PLAIN, false);

        self::assertResponseStatusCodeSame(422);
        $violations = $this->json()['violations'] ?? null;
        self::assertIsArray($violations);
        self::assertIsArray($violations[0]);
        self::assertSame('value', $violations[0]['propertyPath'] ?? null);
        self::assertSame(['reason' => 'too_long'], array_intersect_key(\is_array($violations[0]['payload'] ?? null) ? $violations[0]['payload'] : [], ['reason' => true]));
    }

    /** A file asked for by a screen names no type it would rather have, and is answered as the rest. */
    public function testARequestNamingNoTypeReadsTheProblem(): void
    {
        $this->meeting(new BusyProblem(), self::PLAIN, false, '*/*');

        self::assertResponseStatusCodeSame(409);
        self::assertSame(BusyProblem::TYPE, $this->json()['type'] ?? null);
    }

    /** A link the browser follows itself is read by a person: a page, never a problem's JSON. */
    public function testALinkTheBrowserFollowsStaysAPage(): void
    {
        $this->meeting(new BusyProblem(), self::PLAIN, false, 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8');

        self::assertResponseStatusCodeSame(409);
        self::assertStringStartsWith('text/html', (string) $this->client->getResponse()->headers->get('Content-Type'));
    }

    /** What is not a problem of ours says none of its words off debug. */
    #[TestWith([self::PLAIN], 'a plain controller')]
    #[TestWith([self::RESOURCE], 'a resource')]
    public function testAnyOtherErrorSaysNothingOfItself(string $path): void
    {
        $this->meeting(new \RuntimeException('SQLSTATE on db.internal'), $path, false);

        self::assertResponseStatusCodeSame(500);
        self::assertStringNotContainsString('db.internal', (string) $this->client->getResponse()->getContent());
    }

    /** A problem added to the source is held to all of the above, or this reds. */
    public function testEveryProblemOfTheSourceIsHeldHere(): void
    {
        $found = [];
        $files = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2).'/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            ++$files;
            $source = (string) file_get_contents($file->getPathname());
            if (1 !== preg_match('/^(?:(?:final|readonly|abstract) )*class (\w+)[^{]*\b(?:extends|implements)\b/m', $source, $class) || 1 !== preg_match('/^namespace ([\w\\\\]+);/m', $source, $namespace)) {
                continue;
            }
            $name = $namespace[1].'\\'.$class[1];
            // The development fixtures' bundle is not installed everywhere, and answers no request.
            if (str_starts_with($name, 'App\\DataFixtures\\') || !class_exists($name)) {
                continue;
            }
            if (is_subclass_of($name, ProblemExceptionInterface::class) && !new \ReflectionClass($name)->isAbstract()) {
                $found[] = $name;
            }
        }
        sort($found);

        self::assertGreaterThan(1000, $files, 'the source was read');
        self::assertSame(array_keys(self::problems()), $found);
    }

    private function meeting(\Throwable $met, string $path, bool $debug, string $accept = 'application/json, text/plain, */*'): void
    {
        if (!$debug) {
            self::ensureKernelShutdown();
            $this->client = static::createClient(['debug' => false]);
            $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
            $this->client->setServerParameter('HTTP_ACCEPT_LANGUAGE', 'fr');
        }
        $company = $this->createCompany('Acme');
        $this->createUser('admin@twes.local', 'password-1234', $company, ['*'], 'admin');
        $this->login('admin@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
        $this->client->getKernel()->shutdown();
        $this->client->getKernel()->boot();
        $this->client->disableReboot();
        static::getContainer()->get(FailingAnswers::class)->failBeforeTheWork($met);

        $this->client->request('GET', \sprintf($path, $company->getId()->toRfc4122()), server: ['HTTP_ACCEPT' => $accept]);
    }
}
