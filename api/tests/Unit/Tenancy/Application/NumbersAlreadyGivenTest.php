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
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Model\NumberingSeries;
use App\Tenancy\Domain\ValueObject\NumberFormat;
use App\Tenancy\Domain\ValueObject\PrintedSequence;
use App\Tenancy\Domain\ValueObject\ResetPeriod;
use App\Tests\Support\InMemoryNumberingSeries;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class NumbersAlreadyGivenTest extends TestCase
{
    private Company $company;
    private Establishment $establishment;
    private InMemoryNumberingSeries $series;

    protected function setUp(): void
    {
        $now = new \DateTimeImmutable('2026-01-01');
        $this->company = new Company('ACME', 'TN', 'TND', 'fr', 'Africa/Tunis', $now);
        $this->establishment = Establishment::create($this->company, '001', 'Siège', true, $now);
        $this->series = new InMemoryNumberingSeries();
    }

    /** @return iterable<string, array{string, list<string>, int, array{next: string, last: string}|null}> */
    public static function formats(): iterable
    {
        yield 'a month printed without its year comes round with its numbers' => ['001-DEV-{MM}-{SEQ:5}', ['001-DEV-11-00120'], 1, ['next' => '001-DEV-12-00001', 'last' => '001-DEV-11-00120']];
        yield 'the furthest of the months, whatever comes first' => ['001-DEV-{MM}-{SEQ:5}', ['001-DEV-12-00003', '001-DEV-02-00120', '001-DEV-05-00040'], 1, ['next' => '001-DEV-12-00001', 'last' => '001-DEV-02-00120']];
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
        $given = $this->given($carried);

        self::assertSame($met, $given->metBegunAt($next, ResetPeriod::Never, $this->company, 'quote', new NumberFormat($format), '001'));
        self::assertNull($given->metBegunAt($next, ResetPeriod::Never, $this->company, 'invoice', new NumberFormat($format), '001'), 'each kind of document its own numbers');
    }

    /**
     * A clock that ran ahead gave numbers of a period still to come, and was set right: another series reaching that
     * period would meet them there, months after the format or the code that leads to them was typed.
     *
     * @return iterable<string, array{string, ResetPeriod, string, list<string>, int, array{next: string, last: string}|null}>
     */
    public static function clocksRunAhead(): iterable
    {
        yield 'a later month' => ['DEV-{YYYY}-{MM}-{SEQ:4}', ResetPeriod::Never, '2027-02-10', ['DEV-2027-02-0009'], 5, ['next' => 'DEV-2026-12-0005', 'last' => 'DEV-2027-02-0009']];
        yield 'a later year' => ['DEV-{YYYY}-{SEQ:4}', ResetPeriod::Never, '2028-01-01', ['DEV-2028-0009'], 5, ['next' => 'DEV-2026-0005', 'last' => 'DEV-2028-0009']];
        yield 'a later year of two digits' => ['DEV-{YY}-{SEQ:4}', ResetPeriod::Never, '2028-01-01', ['DEV-28-0009'], 5, ['next' => 'DEV-26-0005', 'last' => 'DEV-28-0009']];
        yield 'counted past it by then' => ['DEV-{YYYY}-{SEQ:4}', ResetPeriod::Never, '2028-01-01', ['DEV-2028-0009'], 10, null];
        yield 'started again by then' => ['DEV-{YYYY}-{SEQ:4}', ResetPeriod::Yearly, '2028-01-01', ['DEV-2028-0009'], 10, ['next' => 'DEV-2026-0010', 'last' => 'DEV-2028-0009']];
        yield 'started again by the month' => ['DEV-{YYYY}-{MM}-{SEQ:4}', ResetPeriod::Monthly, '2027-01-05', ['DEV-2027-01-0009'], 10, ['next' => 'DEV-2026-12-0010', 'last' => 'DEV-2027-01-0009']];
        yield 'the same year, not started again' => ['DEV-{YYYY}-{MM}-{SEQ:4}', ResetPeriod::Yearly, '2027-01-05', ['DEV-2026-12-0009'], 10, null];
    }

    /**
     * @param list<string>                           $carried
     * @param array{next: string, last: string}|null $met
     */
    #[DataProvider('clocksRunAhead')]
    public function testNumbersOfAPeriodStillToComeAreMetToo(string $format, ResetPeriod $reset, string $ranTo, array $carried, int $next, ?array $met): void
    {
        $this->numberedOn($ranTo);

        self::assertSame($met, $this->given($carried)->metBegunAt($next, $reset, $this->company, 'quote', new NumberFormat($format), '001'));
    }

    /** The series that gave them counts on from them once there, whether it starts again each year or never. */
    public function testTheSeriesThatGaveThemGoesOnPastThem(): void
    {
        foreach ([ResetPeriod::Yearly, ResetPeriod::Never] as $reset) {
            $this->series->series = [];
            $own = $this->numberedOn('2028-01-01');

            self::assertNull($this->given(['DEV-2028-0001'])->metBySeries($own, new NumberFormat('DEV-{YYYY}-{SEQ:4}'), $reset), $reset->value);
            self::assertSame(['next' => 'DEV-2026-0002', 'last' => 'DEV-2028-0009'], $this->given(['DEV-2028-0009'])->metBySeries($own, new NumberFormat('DEV-{YYYY}-{SEQ:4}'), $reset), $reset->value);
        }
    }

    private function numberedOn(string $day): NumberingSeries
    {
        $day = new \DateTimeImmutable($day);
        $series = NumberingSeries::create($this->company, $this->establishment, 'quote', new NumberFormat('AUTRE-{YYYY}-{SEQ:4}'), ResetPeriod::Yearly, true, $day);
        $series->allocate($day, $day);
        $this->series->save($series);

        return $series;
    }

    /** @param list<string> $carried */
    private function given(array $carried): NumbersAlreadyGiven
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

                return [] === $numbers ? null : max(\array_map(static fn (string $number): int => (int) substr($number, \strlen($printed->before)), $numbers));
            }
        };

        // The 31st, past the end of the month before and of five others.
        return new NumbersAlreadyGiven([$documents], $this->series, new MockClock('2026-12-31 12:00:00 UTC'));
    }
}
