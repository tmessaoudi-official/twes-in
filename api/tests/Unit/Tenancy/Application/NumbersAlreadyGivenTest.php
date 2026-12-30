<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Tenancy\Application;

use App\Tenancy\Application\Numbering\NumbersAlreadyGiven;
use App\Tenancy\Application\Numbering\NumbersGiven;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\ValueObject\NumberFormat;
use App\Tenancy\Domain\ValueObject\PrintedSequence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class NumbersAlreadyGivenTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>, int, array{next: string, last: string}|null}> */
    public static function formats(): iterable
    {
        yield 'a month printed without its year comes round with its numbers' => ['001-DEV-{MM}-{SEQ:5}', ['001-DEV-11-00120'], 1, ['next' => '001-DEV-11-00001', 'last' => '001-DEV-11-00120']];
        yield 'the furthest of the months, whatever comes first' => ['001-DEV-{MM}-{SEQ:5}', ['001-DEV-12-00003', '001-DEV-02-00120', '001-DEV-05-00040'], 1, ['next' => '001-DEV-02-00001', 'last' => '001-DEV-02-00120']];
        yield 'past every one of them' => ['001-DEV-{MM}-{SEQ:5}', ['001-DEV-12-00003', '001-DEV-11-00120'], 121, null];
        yield 'with its year, a month gone never comes back' => ['001-DEV-{YYYY}-{MM}-{SEQ:5}', ['001-DEV-2026-11-00120'], 1, null];
        yield 'with its year, this month still does' => ['001-DEV-{YYYY}-{MM}-{SEQ:5}', ['001-DEV-2026-12-00120'], 7, ['next' => '001-DEV-2026-12-00007', 'last' => '001-DEV-2026-12-00120']];
    }

    /**
     * @param list<string>                           $carried
     * @param array{next: string, last: string}|null $met
     */
    #[DataProvider('formats')]
    public function testEveryPeriodAFormatPrintsAgainIsAskedFor(string $format, array $carried, int $next, ?array $met): void
    {
        $documents = new readonly class($carried) implements NumbersGiven {
            /** @param list<string> $carried */
            public function __construct(private array $carried)
            {
            }

            public function documentTypes(): array
            {
                return ['quote'];
            }

            public function highest(Uuid $companyId, string $documentType, PrintedSequence $printed): ?int
            {
                $numbers = array_filter($this->carried, static fn (string $number): bool => str_starts_with($number, $printed->before));

                return [] === $numbers ? null : max(array_map(static fn (string $number): int => (int) substr($number, \strlen($printed->before)), $numbers));
            }
        };
        // The 31st, past the end of the month before and of five others.
        $given = new NumbersAlreadyGiven([$documents], new MockClock('2026-12-31 12:00:00 UTC'));
        $company = new Company('ACME', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable('2026-01-01'));

        self::assertSame($met, $given->metFrom($next, $company, 'quote', new NumberFormat($format), '001'));
        self::assertNull($given->metFrom($next, $company, 'invoice', new NumberFormat($format), '001'), 'each kind of document its own numbers');
    }
}
