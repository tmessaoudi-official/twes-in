<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Domain\Model;

use App\Shared\Domain\Service\CompanyOwned;
use App\Tenancy\Domain\Exception\InvalidNumbering;
use App\Tenancy\Domain\ValueObject\NumberFormat;
use App\Tenancy\Domain\ValueObject\ResetPeriod;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * How one establishment numbers one document type (docs/SPEC.md § 7, 2026-09-13): a format, the number the sequence
 * resumes at and when it starts again. A row rather than a setting, because gapless numbering locks it in the issuing
 * transaction (AllocateNumber). Once a document carries a number from it, the sequence resumes where it stands: its
 * format and reset period still change, the next number no longer does, so no number is skipped or issued twice.
 * A company starts with one default series per document type its preset numbers, on its default establishment.
 */
#[ORM\Entity]
#[ORM\Table(name: 'numbering_series')]
#[ORM\Index(name: 'idx_numbering_series_company', columns: ['company_id'])]
#[ORM\Index(name: 'idx_numbering_series_establishment', columns: ['establishment_id'])]
#[ORM\UniqueConstraint(name: 'uniq_numbering_series_default', columns: ['establishment_id', 'document_type'], options: ['where' => 'is_default'])]
class NumberingSeries implements CompanyOwned
{
    public const string DOCUMENT_TYPE = '/^[a-z][a-z_]{0,31}$/D';

    /**
     * How far a sequence may be told to resume. The database counts it to 2,147,483,647: this leaves room for the numbers
     * still to come, and takes a paper sequence written as year, month and number, 2026120057.
     */
    public const int NEXT_NUMBER_MAX = 2_100_000_000;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\ManyToOne(targetEntity: Establishment::class)]
    #[ORM\JoinColumn(name: 'establishment_id', nullable: false, onDelete: 'CASCADE')]
    private Establishment $establishment;

    #[ORM\Column(length: 32)]
    private string $documentType;

    #[ORM\Column(length: NumberFormat::MAX_LENGTH)]
    private string $format;

    #[ORM\Column]
    private int $nextNumber = 1;

    #[ORM\Column(length: 16, enumType: ResetPeriod::class)]
    private ResetPeriod $resetPeriod;

    /** The year and month of the last number issued; null until a document carries one. */
    #[ORM\Column(name: 'last_reset_year', nullable: true)]
    private ?int $lastNumberedYear = null;

    #[ORM\Column(name: 'last_reset_month', type: Types::SMALLINT, nullable: true)]
    private ?int $lastNumberedMonth = null;

    /** The day of the last number issued; null until a document numbered since the day was kept carries one. */
    #[ORM\Column(name: 'last_numbered_day', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastNumberedDay = null;

    /** Until when an operator lets the series take a day before its last one, within the period it counts in. */
    #[ORM\Column(name: 'earlier_day_allowed_until', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $earlierDayAllowedUntil = null;

    #[ORM\Column]
    private bool $isDefault = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /** Doctrine counts each save, so an editor of an older version is told rather than overwriting it. */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $version = 1;

    private function __construct(Company $company, Establishment $establishment, string $documentType, \DateTimeImmutable $now)
    {
        if (1 !== preg_match(self::DOCUMENT_TYPE, $documentType)) {
            throw new InvalidNumbering('documentType', \sprintf('"%s" is not a document type.', $documentType), 'unknown_choice');
        }
        $this->id = Uuid::v7();
        $this->company = $company;
        $this->establishment = $establishment;
        $this->documentType = $documentType;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /** @throws InvalidNumbering */
    public static function create(Company $company, Establishment $establishment, string $documentType, NumberFormat $format, ResetPeriod $resetPeriod, bool $isDefault, \DateTimeImmutable $now): self
    {
        self::assertPrintsItsPeriod($format, $resetPeriod);
        self::assertNumbersFit($format, $establishment);
        $series = new self($company, $establishment, $documentType, $now);
        $series->format = $format->pattern;
        $series->resetPeriod = $resetPeriod;
        $series->isDefault = $isDefault;

        return $series;
    }

    /**
     * Until a document carries a number from it the sequence may resume anywhere from one, so a company moving from
     * another tool continues where it stopped; afterwards it resumes where it stands, named as it was shown today: at one
     * again in a later period, though the sequence itself moves only with the period's first number.
     *
     * @return bool whether anything changed
     *
     * @throws InvalidNumbering
     */
    public function revise(NumberFormat $format, ResetPeriod $resetPeriod, int $nextNumber, \DateTimeImmutable $now): bool
    {
        if ($nextNumber < 1) {
            throw new InvalidNumbering('nextNumber', 'A sequence resumes at one or above.', 'sequence_from', ['next' => 1]);
        }
        self::assertPrintsItsPeriod($format, $resetPeriod);
        // A format kept from before is judged only once it changes: its numbers may never grow that long.
        if ($format->pattern !== $this->format) {
            self::assertNumbersFit($format, $this->establishment);
        }
        if ($this->isNumbered()) {
            $shown = $this->nextOn($now->setTimezone(new \DateTimeZone($this->company->getTimezone())));
            if ($nextNumber !== $shown && $nextNumber !== $this->nextNumber) {
                throw new InvalidNumbering('nextNumber', \sprintf('Documents already carry numbers from this series: it resumes at %d, so no number is skipped or issued twice.', $shown), 'sequence_from', ['next' => $shown]);
            }
            $nextNumber = $this->nextNumber;
        } elseif ($nextNumber > self::NEXT_NUMBER_MAX && $nextNumber !== $this->nextNumber) {
            throw new InvalidNumbering('nextNumber', \sprintf('A sequence resumes at %d at most.', self::NEXT_NUMBER_MAX), 'at_most', ['max' => self::NEXT_NUMBER_MAX]);
        }
        if ($format->pattern === $this->format && $resetPeriod === $this->resetPeriod && $nextNumber === $this->nextNumber) {
            return false;
        }
        $this->format = $format->pattern;
        $this->resetPeriod = $resetPeriod;
        $this->nextNumber = $nextNumber;
        $this->updatedAt = $now;

        return true;
    }

    /**
     * The number a document issued on that day carries, and the sequence moved on. The day is the company's own. The
     * sequence starts again at one on the first number of a later year (yearly) or month (monthly); the first number
     * ever issued resumes where the company left the sequence. A day before the month of the last number is refused,
     * because starting again there would issue that month's numbers twice.
     *
     * @throws InvalidNumbering
     */
    public function allocate(\DateTimeImmutable $issueDay, \DateTimeImmutable $now): string
    {
        $this->nextNumber = $this->sequenceOn($issueDay, $now);
        $number = $this->preview($issueDay);
        ++$this->nextNumber;
        [$this->lastNumberedYear, $this->lastNumberedMonth] = [(int) $issueDay->format('Y'), (int) $issueDay->format('n')];
        $day = new \DateTimeImmutable($issueDay->format('Y-m-d'));
        if (null === $this->lastNumberedDay || $day > $this->lastNumberedDay) {
            $this->lastNumberedDay = $day;
        }
        $this->updatedAt = $now;

        return $number;
    }

    /**
     * The number a document issued on that day would carry, the series left as it is: what a person is told before
     * issuing (docs/SPEC.md § 7, 2026-09-26 23:04, a precise preview before what cannot be undone). Another document
     * issued in between takes it first; the one issued then carries the next.
     *
     * @throws InvalidNumbering
     */
    public function numberFor(\DateTimeImmutable $issueDay, \DateTimeImmutable $now): string
    {
        return new NumberFormat($this->format)->render($this->sequenceOn($issueDay, $now), $issueDay, $this->establishment->getCode());
    }

    /**
     * Lets the series take a day before its last number's until that moment, within the period its sequence counts in: the
     * way back from a computer clock that ran ahead and issued documents on a day not come yet (docs/SPEC.md § 7, Q7).
     * An operator gives it, the trail says who and why. A monthly sequence never goes back into an earlier month, nor a
     * yearly one into an earlier year: there it would give those numbers again.
     *
     * @throws InvalidNumbering when the moment has already passed
     */
    public function allowEarlierDays(\DateTimeImmutable $until, \DateTimeImmutable $now): void
    {
        if ($until <= $now) {
            throw new InvalidNumbering('until', 'An earlier day is allowed until a moment still to come.', 'after_now');
        }
        $this->earlierDayAllowedUntil = $until;
        $this->updatedAt = $now;
    }

    /**
     * Ends at once an allowance still in force, given too long or to the wrong company: an earlier day is refused again.
     * One that ran out by itself, or none, is left as it is.
     *
     * @return bool whether one was in force
     */
    public function endEarlierDays(\DateTimeImmutable $now): bool
    {
        if (null === $this->earlierDayAllowedUntil || $now >= $this->earlierDayAllowedUntil) {
            return false;
        }
        $this->earlierDayAllowedUntil = null;
        $this->updatedAt = $now;

        return true;
    }

    /**
     * Where the sequence stands for a document issued on that day: at one again on the first number of a later year
     * (yearly) or month (monthly). The day is the company's today, read from the clock, so a day before the last number's
     * is a clock set back: within the month it would date a document before the one numbered just before it, and in an
     * earlier month starting again there would issue that month's numbers twice. Both are refused, saying both days;
     * an operator's allowance lifts the first, never the second within a period the sequence starts again in.
     *
     * @throws InvalidNumbering
     */
    private function sequenceOn(\DateTimeImmutable $issueDay, \DateTimeImmutable $now): int
    {
        if (null === $this->lastNumberedYear) {
            return $this->nextNumber;
        }
        $period = [(int) $issueDay->format('Y'), (int) $issueDay->format('n')];
        $last = [$this->lastNumberedYear, $this->lastNumberedMonth ?? 1];
        $allowed = null !== $this->earlierDayAllowedUntil && $now < $this->earlierDayAllowedUntil;
        $samePeriod = match ($this->resetPeriod) {
            ResetPeriod::Yearly => $period[0] === $last[0],
            ResetPeriod::Monthly => $period === $last,
            ResetPeriod::Never => true,
        };
        $today = $issueDay->format('Y-m-d');
        if ($period < $last && !($allowed && $samePeriod)) {
            // The last number's day where it was kept, else the first of its month: either reads as a day on the screen.
            $lastDay = $this->lastNumberedDay?->format('Y-m-d') ?? \sprintf('%04d-%02d-01', $last[0], $last[1]);
            throw new InvalidNumbering('issueDate', \sprintf('A number cannot be issued on %s, before %s, the day of the last one: check the computer\'s clock.', $today, $lastDay), 'before_last_period', ['last' => $lastDay, 'today' => $today]);
        }
        $lastDay = $this->lastNumberedDay?->format('Y-m-d');
        if (null !== $lastDay && $today < $lastDay && !$allowed) {
            throw new InvalidNumbering('issueDate', \sprintf('The last number was issued on %s and today reads %s: a document would be dated before the one numbered just before it. Check the computer\'s clock.', $lastDay, $today), 'before_last_day', ['last' => $lastDay, 'today' => $today]);
        }

        return $this->nextOn($issueDay);
    }

    /**
     * A sequence that starts again at one prints the period it starts again in: otherwise the first number of a new
     * year or month is a number the series already gave, and every document of that period is refused as taken.
     *
     * @throws InvalidNumbering
     */
    private static function assertPrintsItsPeriod(NumberFormat $format, ResetPeriod $resetPeriod): void
    {
        $reason = ResetPeriod::Monthly === $resetPeriod ? 'format_prints_month' : 'format_prints_year';
        $message = match ($resetPeriod) {
            ResetPeriod::Yearly => $format->printsYear() ? null : 'A series that starts again each year prints the year, {YYYY} or {YY}: otherwise the first number of a new year is one it already gave.',
            ResetPeriod::Monthly => $format->printsYear() && $format->printsMonth() ? null : 'A series that starts again each month prints the month and the year, {MM} with {YYYY} or {YY}: otherwise the first number of a new month is one it already gave.',
            ResetPeriod::Never => null,
        };
        if (null !== $message) {
            throw new InvalidNumbering('format', $message, $reason);
        }
    }

    /** @throws InvalidNumbering */
    private static function assertNumbersFit(NumberFormat $format, Establishment $establishment): void
    {
        $longest = $format->longestFor($establishment->getCode());
        if ($longest > NumberFormat::MAX_LENGTH) {
            throw new InvalidNumbering('format', \sprintf('Numbers of this format could come to %d characters, and a document keeps %d.', $longest, NumberFormat::MAX_LENGTH), 'numbers_of_format_too_long', ['length' => $longest, 'max' => NumberFormat::MAX_LENGTH]);
        }
    }

    /** Whether a document carries a number from this series. */
    public function isNumbered(): bool
    {
        return null !== $this->lastNumberedYear;
    }

    /** The furthest month it gave a number in, by its first day: past today's when a clock ran ahead; null before any. */
    public function furthestMonth(): ?\DateTimeImmutable
    {
        if (null === $this->lastNumberedYear) {
            return null;
        }
        $last = new \DateTimeImmutable(\sprintf('%04d-%02d-01', $this->lastNumberedYear, $this->lastNumberedMonth ?? 1));

        return max($last, $this->lastNumberedDay?->modify('first day of this month') ?? $last);
    }

    /**
     * Where the sequence stands on that day: at one again once a later year (yearly) or month (monthly) began, else
     * after its last number. `$reset` asks it for another way of starting again than the series' own. Nothing is
     * refused here, a clock set back included: the issue refuses it, and a page showing the series still opens.
     */
    public function nextOn(\DateTimeImmutable $day, ?ResetPeriod $reset = null): int
    {
        if (null === $this->lastNumberedYear) {
            return $this->nextNumber;
        }
        $period = [(int) $day->format('Y'), (int) $day->format('n')];
        $last = [$this->lastNumberedYear, $this->lastNumberedMonth ?? 1];

        return ($reset ?? $this->resetPeriod)->startsAgain($last, $period) ? 1 : $this->nextNumber;
    }

    /** The number the next document would carry if it were issued on that day. */
    public function preview(\DateTimeImmutable $date): string
    {
        return new NumberFormat($this->format)->render($this->nextOn($date), $date, $this->establishment->getCode());
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function getEstablishment(): Establishment
    {
        return $this->establishment;
    }

    public function getDocumentType(): string
    {
        return $this->documentType;
    }

    public function getFormat(): string
    {
        return $this->format;
    }

    public function getNextNumber(): int
    {
        return $this->nextNumber;
    }

    public function getResetPeriod(): ResetPeriod
    {
        return $this->resetPeriod;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }
}
