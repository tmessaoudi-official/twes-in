<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Domain\Model;

use App\Licensing\Domain\Exception\InvalidSubscription;
use App\Licensing\Domain\ValueObject\Access;
use App\Licensing\Domain\ValueObject\BillingPeriod;
use App\Licensing\Domain\ValueObject\CoveredDay;
use App\Licensing\Domain\ValueObject\LicensingDefaults;
use App\Licensing\Domain\ValueObject\PeriodUnit;
use App\Licensing\Domain\ValueObject\Stage;
use App\Licensing\Domain\ValueObject\Standing;
use App\Licensing\Domain\ValueObject\SubscriptionTerms;
use App\Licensing\Domain\ValueObject\UnpaidMode;
use App\Shared\Domain\Service\CompanyOwned;
use App\Shared\Domain\ValueObject\DrawnVersion;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A company's subscription (docs/SPEC.md § 7, 2026-09-17): its terms and, derived from them at any instant, where it
 * stands. Nothing flips a flag when a date passes: the standing is computed from the dates on every request. A company
 * without one is not managed by licensing and keeps full access. Only platform operators change it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'subscription')]
#[ORM\UniqueConstraint(name: 'uniq_subscription_company', columns: ['company_id'])]
class Subscription implements CompanyOwned
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\OneToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(name: 'company_id', nullable: false, onDelete: 'CASCADE')]
    private Company $company;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $periodCount;

    #[ORM\Column(length: 8)]
    private string $periodUnit;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $trialEndsAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $paidUntil;

    #[ORM\Column(type: Types::DECIMAL, precision: 13, scale: 3, nullable: true)]
    private ?string $price;

    #[ORM\Column(length: 3, nullable: true)]
    private ?string $currency;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $graceDays;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $unpaidMode;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $holdDays;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /**
     * The end of covered time its owners were last told is near, so each end is told once. Written by the repository
     * alone, outside the version: telling the owners is no change to the terms an operator may be editing.
     */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lapseToldFor = null;

    /**
     * Moved by every change of the terms, which a page names as it read them. Counted here rather than by Doctrine, whose
     * own starts every row at 1: terms stopped then set anew would answer to a page left open on the former ones. Every
     * writer holds the row first (`lockedOfCompany`), so none is lost.
     */
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $version;

    public function __construct(Company $company, SubscriptionTerms $terms, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7();
        $this->company = $company;
        $this->hold($terms);
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->version = DrawnVersion::first();
    }

    public function revise(SubscriptionTerms $terms, \DateTimeImmutable $now): void
    {
        $this->hold($terms, $this->getTerms());
        $this->updatedAt = $now;
        ++$this->version;
    }

    /**
     * @param \DateTimeImmutable|null $declaredAt when a payment the operator has not decided on waits, the moment it
     *                                            was declared: it keeps the company open for the hold days
     */
    public function standingAt(\DateTimeImmutable $now, LicensingDefaults $defaults, ?\DateTimeImmutable $declaredAt = null): Standing
    {
        $terms = $this->getTerms();
        $coveredUntil = $terms->coveredUntil();
        $graceEndsAt = $this->onTheCompanysCalendar($coveredUntil, \sprintf('+%d days', $terms->graceDays ?? $defaults->graceDays));

        if ($now <= $coveredUntil) {
            $stage = null !== $terms->paidUntil && $terms->paidUntil >= $coveredUntil ? Stage::Paid : Stage::Trial;

            return new Standing($stage, Access::Full, $coveredUntil, $graceEndsAt, self::daysBetween($now, $coveredUntil));
        }
        if ($now <= $graceEndsAt) {
            return new Standing(Stage::Grace, Access::Full, $coveredUntil, $graceEndsAt, self::daysBetween($now, $graceEndsAt));
        }
        $holdDays = $terms->holdDays ?? $defaults->holdDays;
        // A hold of zero days is no hold: its end would be the declaration's own instant, which a read in that second meets.
        if (null !== $declaredAt && $holdDays > 0) {
            $heldUntil = $this->onTheCompanysCalendar($declaredAt, \sprintf('+%d days', $holdDays));
            if ($now <= $heldUntil) {
                return new Standing(Stage::Held, Access::Full, $coveredUntil, $graceEndsAt, self::daysBetween($now, $heldUntil));
            }
        }
        $access = match ($terms->unpaidMode ?? $defaults->unpaidMode) {
            UnpaidMode::ReadOnly => Access::ReadOnly,
            UnpaidMode::Locked => Access::Locked,
        };

        return new Standing(Stage::Unpaid, $access, $coveredUntil, $graceEndsAt, null);
    }

    /**
     * Carries the covered time forward by whole billing periods, from where it ends or from today, whichever is later:
     * paying now buys the time ahead, never time already spent unpaid. The last day reached is covered whole, whatever
     * the hour of the confirmation.
     */
    public function coverPeriods(int $periods, \DateTimeImmutable $now): void
    {
        if ($periods < 1) {
            throw new InvalidSubscription('periods', 'A payment covers at least one period.', 'at_least', ['min' => 1]);
        }
        $terms = $this->getTerms();
        $from = max($terms->coveredUntil(), $now);
        $zone = new \DateTimeZone($this->company->getTimezone());
        $until = $this->onTheCompanysCalendar($from, $terms->period->shift($periods));
        if (CoveredDay::isPastTheLast($until, $zone)) {
            throw new InvalidSubscription('periods', \sprintf('A subscription covers no day after %s.', CoveredDay::LAST), InvalidSubscription::COVERED_TOO_FAR, ['day' => CoveredDay::LAST]);
        }
        $this->paidUntil = CoveredDay::endOf($until, $zone);
        $this->updatedAt = $now;
        ++$this->version;
    }

    /**
     * A moment moved by days, months or years as the company's calendar counts them, given back in the zone it came in:
     * on a UTC instant, a payment at 00:28 on 1 December in Tunis counted its months from 30 November, and a day ending
     * at 23:59:59 in Paris ended an hour into the next once summer time began.
     */
    private function onTheCompanysCalendar(\DateTimeImmutable $moment, string $shift): \DateTimeImmutable
    {
        return $moment->setTimezone(new \DateTimeZone($this->company->getTimezone()))->modify($shift)->setTimezone($moment->getTimezone());
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getTerms(): SubscriptionTerms
    {
        return new SubscriptionTerms(
            new BillingPeriod($this->periodCount, PeriodUnit::from($this->periodUnit)),
            $this->trialEndsAt,
            $this->paidUntil,
            $this->price,
            $this->currency,
            $this->graceDays,
            null === $this->unpaidMode ? null : UnpaidMode::from($this->unpaidMode),
            $this->holdDays,
        );
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @param SubscriptionTerms|null $held the terms these replace: a day held past the last one, written before days were
     *                                     bounded, is sent back with every other change and is no new one
     *
     * @throws InvalidSubscription when a day covered is past the last one a subscription may reach
     */
    private function hold(SubscriptionTerms $terms, ?SubscriptionTerms $held = null): void
    {
        $zone = new \DateTimeZone($this->company->getTimezone());
        $day = static fn (?\DateTimeImmutable $end): ?string => $end?->setTimezone($zone)->format('Y-m-d');
        $ends = ['trialEndsOn' => [$terms->trialEndsAt, $held?->trialEndsAt], 'paidThrough' => [$terms->paidUntil, $held?->paidUntil]];
        foreach ($ends as $field => [$end, $before]) {
            if (null !== $end && CoveredDay::isPastTheLast($end, $zone) && $day($end) !== $day($before)) {
                throw new InvalidSubscription($field, \sprintf('A subscription covers no day after %s.', CoveredDay::LAST), 'on_or_before', ['day' => CoveredDay::LAST]);
            }
        }
        $this->periodCount = $terms->period->count;
        $this->periodUnit = $terms->period->unit->value;
        $this->trialEndsAt = $terms->trialEndsAt;
        $this->paidUntil = $terms->paidUntil;
        $this->price = $terms->price;
        $this->currency = $terms->currency;
        $this->graceDays = $terms->graceDays;
        $this->unpaidMode = $terms->unpaidMode?->value;
        $this->holdDays = $terms->holdDays;
    }

    /** Whether its owners were already told this end of covered time is near. */
    public function wasToldOfLapse(\DateTimeImmutable $coveredUntil): bool
    {
        return $this->lapseToldFor?->getTimestamp() === $coveredUntil->getTimestamp();
    }

    /** Whole days from one instant to a later one, a started day counting as one. */
    private static function daysBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return (int) ceil(($to->getTimestamp() - $from->getTimestamp()) / 86400);
    }
}
