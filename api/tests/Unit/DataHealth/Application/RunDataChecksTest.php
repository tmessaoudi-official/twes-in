<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\DataHealth\Application;

use App\DataHealth\Application\CheckRun;
use App\DataHealth\Application\DataFinding;
use App\DataHealth\Application\DeclaresDataChecks;
use App\DataHealth\Application\RunDataChecks;
use App\Identity\Domain\Model\User;
use App\Identity\Domain\ValueObject\Email;
use App\Shared\Application\Notification;
use App\Tenancy\Application\Company\DemoCompanies;
use App\Tests\Support\InMemoryCompanies;
use App\Tests\Support\InMemoryNotifications;
use App\Tests\Support\InMemoryUsers;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class RunDataChecksTest extends TestCase
{
    public function testACheckThatCannotRunIsToldAsAFindingAndTheOthersStillRun(): void
    {
        $users = new InMemoryUsers();
        $operator = new User(Email::fromString('operator@example.test'), 'Operator', 'fr', new \DateTimeImmutable('2026-10-01T08:00:00Z'));
        $operator->setPlatformOperator(true, new \DateTimeImmutable('2026-10-01T08:00:00Z'));
        $users->save($operator);
        $notifications = new InMemoryNotifications();
        $checks = new RunDataChecks([
            self::declaring('a.first', static function (): iterable {
                yield new DataFinding('a.first', null, 'half read');
                throw new \RuntimeException('out of range');
            }),
            self::declaring('b.second', static fn (): iterable => [new DataFinding('b.second', null, 'a gap')]),
        ], $users, new InMemoryCompanies(), $notifications, new class implements DemoCompanies {
            public function isDemo(Uuid $companyId): bool
            {
                return false;
            }

            public function all(): array
            {
                return [];
            }
        });

        $runs = $checks->handle();

        self::assertSame(['a.first', 'b.second'], \array_map(static fn (CheckRun $run): string => $run->check, $runs));
        self::assertSame(['half read', 'the check could not run to its end: RuntimeException, out of range'], \array_map(static fn (DataFinding $finding): string => $finding->detail, $runs[0]->findings));
        self::assertSame(['a gap'], \array_map(static fn (DataFinding $finding): string => $finding->detail, $runs[1]->findings));
        self::assertSame(['a.first', 'b.second'], \array_map(static fn (Notification $told): mixed => $told->payload['check'] ?? null, $notifications->published));
    }

    /** @param \Closure(): iterable<DataFinding> $findings */
    private static function declaring(string $check, \Closure $findings): DeclaresDataChecks
    {
        return new readonly class($check, $findings) implements DeclaresDataChecks {
            /** @param \Closure(): iterable<DataFinding> $findings */
            public function __construct(private string $check, private \Closure $findings)
            {
            }

            public function dataChecks(): array
            {
                return [$this->check];
            }

            public function findings(string $check): iterable
            {
                return ($this->findings)();
            }
        };
    }
}
