<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A company's data is scoped only once a request acts for it, and nothing but each provider's own call to the company
 * guard makes it so: a provider that forgets is open to every company. The sweep walks the router, signed in as the
 * owner of one company with a fresh step-up, and asks every route under a company for another company's path. Each
 * must answer as for a company that does not exist, whatever it would have done for its own. The same answer to both
 * proves nothing when it is about the request: each is sent what lets it reach the guard, and says the guard refused it.
 */
final class ForeignCompanySweepTest extends ApiTestCase
{
    use GuardSweep;

    /** The routes the company guard does not answer for, below `/api/`, each with who does. */
    private const array ANSWERED_ELSEWHERE = [
        'POST companies/{companyId}/proof' => 'the proof\'s own membership check, asked before any right',
        'POST companies/{companyId}/proof/passkey' => 'the same: with no passkey asked for first, the answer is about the passkey',
        'POST companies/{companyId}/proof/passkey/options' => 'the same',
        'GET companies/{companyId}/export-jobs/{id}/file' => 'the file\'s own person, whatever the company',
        'GET companies/{companyId}/import-jobs/{id}' => 'the job\'s own person, whatever the company',
    ];

    public function testEveryCompanyRouteAnswersAnotherCompanysOwner404(): void
    {
        $this->createUser('owner@example.test', 'owner-password', $this->createCompany('Ours'));
        $theirs = $this->createCompany('Theirs');
        $this->createUser('their-owner@example.test', 'their-password', $theirs);
        $this->login('owner@example.test', 'owner-password');
        self::assertResponseIsSuccessful();
        $this->stepUp('owner-password');

        $router = static::getContainer()->get(RouterInterface::class);
        [$answered, $unguarded] = [[], []];
        $swept = 0;
        foreach ($router->getRouteCollection()->all() as $name => $route) {
            if (!str_contains($route->getPath(), '{companyId}')) {
                continue;
            }
            $nobody = Uuid::v4()->toRfc4122();
            $path = self::pathOf($router, $name, $route, ['companyId' => $theirs->getId()->toRfc4122()]);
            $nowhere = self::pathOf($router, $name, $route, ['companyId' => $nobody]);
            foreach (self::methodsOf($route) as $method) {
                ++$swept;
                $theirAnswer = $this->answerTo($method, $route, $path, $theirs->getId()->toRfc4122());
                $noAnswer = $this->answerTo($method, $route, $nowhere, $nobody);
                if ($theirAnswer !== $noAnswer || $theirAnswer[0] < 400) {
                    $answered[] = "$method $path ($name) answered {$theirAnswer[0]}, and {$noAnswer[0]} for a company that does not exist";
                }
                // A platform route is its operators' alone: the firewall's rule refuses it before any company is read.
                if (!str_contains($theirAnswer[1], str_starts_with($route->getPath(), '/api/platform/') ? 'Access Denied.' : self::NO_SUCH_COMPANY)) {
                    $unguarded[] = $method.' '.substr($route->getPath(), \strlen('/api/'));
                }
            }
        }

        // Every route under a company, a module's included: losing a module's routes must red, not shrink the sweep.
        self::assertGreaterThan(250, $swept, "the sweep reached $swept company routes");
        self::assertSame([], $answered, 'these routes answer for a company the caller is not a member of');
        self::assertEqualsCanonicalizing(array_keys(self::ANSWERED_ELSEWHERE), $unguarded, 'a route listed that the guard refuses, or one refused before the guard was asked: give it what it reads first (GuardSweep::READ_FIRST)');
    }

    /**
     * The status and the body, the company's id in it written out of the way: a body that names the company it was
     * asked about is the same answer for any company.
     *
     * @return array{int, string}
     */
    private function answerTo(string $method, Route $route, string $path, string $companyId): array
    {
        $this->reachTheGuard($method, $route, $path);
        $response = $this->client->getResponse();

        $body = str_replace($companyId, '{companyId}', (string) $response->getContent());
        $decoded = json_decode($body, true);
        // The debug trace says which line refused, which production never sends: a JSON error's `trace`, and all but
        // the first line of the debug page a plain controller's error renders, which names the message and the status.
        if (\is_array($decoded)) {
            unset($decoded['trace']);
            $body = (string) json_encode($decoded);
        } elseif (str_starts_with($body, '<!-- ')) {
            $body = strtok($body, "\n") ?: '';
        }

        return [$response->getStatusCode(), $body];
    }
}
