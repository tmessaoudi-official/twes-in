<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Licensing\Domain;

use App\Licensing\Domain\Exception\InvalidSubscription;
use App\Licensing\Domain\Model\Subscription;
use App\Licensing\Domain\ValueObject\Access;
use App\Licensing\Domain\ValueObject\BillingPeriod;
use App\Licensing\Domain\ValueObject\CoveredDay;
use App\Licensing\Domain\ValueObject\LicensingDefaults;
use App\Licensing\Domain\ValueObject\PeriodUnit;
use App\Licensing\Domain\ValueObject\Stage;
use App\Licensing\Domain\ValueObject\Standing;
use App\Licensing\Domain\ValueObject\SubscriptionTerms;
use App\Licensing\Domain\ValueObject\UnpaidMode;
use App\Tenancy\Domain\Model\Company;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Subscription::class)]
#[CoversClass(SubscriptionTerms::class)]
#[CoversClass(BillingPeriod::class)]
#[CoversClass(Standing::class)]
#[CoversClass(Access::class)]
final class SubscriptionStandingTest extends TestCase
{
    private const string NOW = '2026-09-17T12:00:00+00:00';

    public function testATrialGivesFullAccessAndCountsTheDaysLeft(): void
    {
        $standing = $this->subscription(trialEndsAt: '2026-09-27T00:00:00+00:00')->standingAt($this->now(), $this->defaults());

        self::assertSame(Stage::Trial, $standing->stage);
        self::assertSame(Access::Full, $standing->access);
        self::assertSame(10, $standing->daysLeft);
        self::assertSame('2026-09-27T00:00:00+00:00', $standing->coveredUntil->format(\DATE_ATOM));
    }

    public function testAPaidPeriodBeyondTheTrialIsWhatCovers(): void
    {
        $standing = $this->subscription(trialEndsAt: '2026-09-01T00:00:00+00:00', paidUntil: '2026-10-01T00:00:00+00:00')
            ->standingAt($this->now(), $this->defaults());

        self::assertSame(Stage::Paid, $standing->stage);
        self::assertSame(Access::Full, $standing->access);
        self::assertSame(14, $standing->daysLeft);
    }

    public function testOnceCoveredTimeEndsTheGracePeriodKeepsFullAccessAndCountsDownToItsEnd(): void
    {
        $standing = $this->subscription(paidUntil: '2026-09-15T12:00:00+00:00')->standingAt($this->now(), $this->defaults(graceDays: 7));

        self::assertSame(Stage::Grace, $standing->stage);
        self::assertSame(Access::Full, $standing->access);
        self::assertSame(5, $standing->daysLeft);
        self::assertSame('2026-09-22T12:00:00+00:00', $standing->graceEndsAt->format(\DATE_ATOM));
    }

    public function testAfterGraceTheCompanyGetsThePlatformsUnpaidMode(): void
    {
        $subscription = $this->subscription(paidUntil: '2026-09-01T00:00:00+00:00');

        $readOnly = $subscription->standingAt($this->now(), $this->defaults(graceDays: 7, mode: UnpaidMode::ReadOnly));
        self::assertSame(Stage::Unpaid, $readOnly->stage);
        self::assertSame(Access::ReadOnly, $readOnly->access);
        self::assertNull($readOnly->daysLeft);

        self::assertSame(Access::Locked, $subscription->standingAt($this->now(), $this->defaults(graceDays: 7, mode: UnpaidMode::Locked))->access);
    }

    public function testTheCompanysOwnTermsOverrideThePlatformDefaults(): void
    {
        $subscription = $this->subscription(paidUntil: '2026-09-01T00:00:00+00:00', graceDays: 30, unpaidMode: UnpaidMode::Locked);
        self::assertSame(Stage::Grace, $subscription->standingAt($this->now(), $this->defaults(graceDays: 7))->stage);

        $noGrace = $this->subscription(paidUntil: '2026-09-17T11:59:59+00:00', graceDays: 0, unpaidMode: UnpaidMode::Locked);
        self::assertSame(Access::Locked, $noGrace->standingAt($this->now(), $this->defaults(graceDays: 7, mode: UnpaidMode::ReadOnly))->access);
    }

    public function testTheLastCoveredInstantIsStillCovered(): void
    {
        $standing = $this->subscription(paidUntil: self::NOW)->standingAt($this->now(), $this->defaults(graceDays: 0));

        self::assertSame(Access::Full, $standing->access);
        self::assertSame(Stage::Paid, $standing->stage);
        self::assertSame(0, $standing->daysLeft);
    }

    public function testRevisingTheTermsReplacesThemAndMovesUpdatedAt(): void
    {
        $subscription = $this->subscription(trialEndsAt: '2026-09-20T00:00:00+00:00');
        $later = new \DateTimeImmutable('2026-09-18T08:00:00+00:00');

        $subscription->revise(new SubscriptionTerms(new BillingPeriod(6, PeriodUnit::Month), null, new \DateTimeImmutable('2027-03-01T00:00:00+00:00'), '120.000', 'TND', 10, UnpaidMode::Locked), $later);

        self::assertSame(6, $subscription->getTerms()->period->count);
        self::assertNull($subscription->getTerms()->trialEndsAt);
        self::assertSame('120.000', $subscription->getTerms()->price);
        self::assertSame($later, $subscription->getUpdatedAt());
        self::assertSame(Stage::Paid, $subscription->standingAt($later, $this->defaults())->stage);
    }

    /** @return iterable<string, array{\Closure(): mixed, string, string, array<string, int>}> */
    public static function invalidTerms(): iterable
    {
        yield 'nothing covered' => [static fn () => new SubscriptionTerms(new BillingPeriod(1, PeriodUnit::Month), null, null), 'paidThrough', InvalidSubscription::TRIAL_OR_PAID, []];
        yield 'a period of zero' => [static fn () => new BillingPeriod(0, PeriodUnit::Month), 'periodCount', 'whole_number_between', ['min' => 1, 'max' => BillingPeriod::MAX_COUNT]];
        yield 'an absurd period' => [static fn () => new BillingPeriod(1201, PeriodUnit::Day), 'periodCount', 'whole_number_between', ['min' => 1, 'max' => BillingPeriod::MAX_COUNT]];
        yield 'a negative grace' => [static fn () => new SubscriptionTerms(new BillingPeriod(1, PeriodUnit::Year), null, new \DateTimeImmutable(), graceDays: -1), 'graceDays', 'whole_number_between', ['min' => 0, 'max' => SubscriptionTerms::MAX_GRACE_DAYS]];
        yield 'a grace over a year' => [static fn () => new SubscriptionTerms(new BillingPeriod(1, PeriodUnit::Year), null, new \DateTimeImmutable(), graceDays: 366), 'graceDays', 'whole_number_between', ['min' => 0, 'max' => SubscriptionTerms::MAX_GRACE_DAYS]];
        yield 'a hold over a year' => [static fn () => new SubscriptionTerms(new BillingPeriod(1, PeriodUnit::Year), null, new \DateTimeImmutable(), holdDays: 366), 'holdDays', 'whole_number_between', ['min' => 0, 'max' => SubscriptionTerms::MAX_GRACE_DAYS]];
        yield 'a price that is no amount' => [static fn () => new SubscriptionTerms(new BillingPeriod(1, PeriodUnit::Year), null, new \DateTimeImmutable(), '12,5', 'TND'), 'price', 'invalid_amount', ['decimals' => 3]];
        yield 'a price without its currency' => [static fn () => new SubscriptionTerms(new BillingPeriod(1, PeriodUnit::Year), null, new \DateTimeImmutable(), '12.500'), 'currency', 'value_required', []];
        yield 'a currency without its price' => [static fn () => new SubscriptionTerms(new BillingPeriod(1, PeriodUnit::Year), null, new \DateTimeImmutable(), null, 'TND'), 'price', 'value_required', []];
        yield 'a currency that is no code' => [static fn () => new SubscriptionTerms(new BillingPeriod(1, PeriodUnit::Year), null, new \DateTimeImmutable(), '12.500', 'dinar'), 'currency', 'unknown_currency', []];
        yield 'a price ending in a new line' => [static fn () => new SubscriptionTerms(new BillingPeriod(1, PeriodUnit::Year), null, new \DateTimeImmutable(), "12.500\n", 'TND'), 'price', 'invalid_amount', ['decimals' => 3]];
        yield 'a currency ending in a new line' => [static fn () => new SubscriptionTerms(new BillingPeriod(1, PeriodUnit::Year), null, new \DateTimeImmutable(), '12.500', "TND\n"), 'currency', 'unknown_currency', []];
    }

    /**
     * Each refusal names the field the screen shows it under, the reason it translates and what that text names.
     *
     * @param \Closure(): mixed  $build
     * @param array<string, int> $params
     */
    #[DataProvider('invalidTerms')]
    public function testTermsThatCannotBeHeldAreRefusedUnderTheirField(\Closure $build, string $field, string $reason, array $params): void
    {
        try {
            $build();
            self::fail('The terms were held.');
        } catch (InvalidSubscription $refused) {
            self::assertSame([$field, $reason, $params], [$refused->field, $refused->reason, $refused->params]);
        }
    }

    public function testCoveringNoPeriodIsRefusedUnderThePeriods(): void
    {
        try {
            $this->subscription(paidUntil: '2026-09-01T00:00:00+00:00')->coverPeriods(0, $this->now());
            self::fail('No period was covered.');
        } catch (InvalidSubscription $refused) {
            self::assertSame(['periods', 'at_least', ['min' => 1]], [$refused->field, $refused->reason, $refused->params]);
        }
    }

    /** Past the year 9999 a stored moment is never read again, so time stops being covered well before it. */
    public function testPeriodsReachingPastTheLastDayCoveredAreRefusedUnderThePeriods(): void
    {
        $subscription = $this->subscription(paidUntil: '2026-09-30T22:59:59+00:00');
        $subscription->revise(new SubscriptionTerms(new BillingPeriod(BillingPeriod::MAX_COUNT, PeriodUnit::Year), null, $subscription->getTerms()->paidUntil), $this->now());

        try {
            $subscription->coverPeriods(60, $this->now());
            self::fail('Seventy-two thousand years were covered.');
        } catch (InvalidSubscription $refused) {
            self::assertSame(['periods', InvalidSubscription::COVERED_TOO_FAR, ['day' => CoveredDay::LAST]], [$refused->field, $refused->reason, $refused->params]);
        }
    }

    public function testAPeriodIsAShiftByItsLengthInItsUnit(): void
    {
        self::assertSame('+14 day', new BillingPeriod(14, PeriodUnit::Day)->shift());
        self::assertSame('+6 month', new BillingPeriod(6, PeriodUnit::Month)->shift());
        self::assertSame('+6 year', new BillingPeriod(3, PeriodUnit::Year)->shift(2));
    }

    public function testFullAccessPermitsEverythingTheRoleGrants(): void
    {
        self::assertTrue(Access::Full->permits('invoice.issue'));
        self::assertTrue(Access::Full->permits('*'));
    }

    public function testReadOnlyPermitsReadingAndPayingOnlyWhateverTheRoleGrants(): void
    {
        self::assertTrue(Access::ReadOnly->permits('invoice.read'));
        self::assertTrue(Access::ReadOnly->permits('subscription.read'));
        self::assertTrue(Access::ReadOnly->permits('subscription.pay'));
        // The accountant's files read the books and write nothing: a company that cannot work still files its taxes.
        self::assertTrue(Access::ReadOnly->permits('accounting.export'));
        self::assertFalse(Access::ReadOnly->permits('invoice.write'));
        self::assertFalse(Access::ReadOnly->permits('invoice.issue'));
        self::assertFalse(Access::ReadOnly->permits('company.settings'));
        // An owner's role grants "*"; the requested permission is what is judged, never the grant.
        self::assertFalse(Access::ReadOnly->permits('*'));
        self::assertFalse(Access::ReadOnly->permits('invoice.read_all.write'));
    }

    public function testLockedPermitsOnlyWhatLeadsOutOfTheLock(): void
    {
        self::assertTrue(Access::Locked->permits('subscription.read'));
        self::assertFalse(Access::Locked->permits('accounting.export'));
        self::assertTrue(Access::Locked->permits('subscription.pay'));
        self::assertFalse(Access::Locked->permits('invoice.read'));
        self::assertFalse(Access::Locked->permits('company.read'));
    }

    /** The grace counts days on the company's calendar: across summer time it still ends at the covered day's hour. */
    public function testTheGraceEndsOnTheCompanysCalendarAcrossSummerTime(): void
    {
        // Covered until 28 March, 23:59:59 in Paris (winter time); summer time starts on the 29th.
        $subscription = $this->subscription(paidUntil: '2026-03-28T22:59:59+00:00', timezone: 'Europe/Paris');

        $standing = $subscription->standingAt(new \DateTimeImmutable('2026-03-20T12:00:00+00:00'), $this->defaults(graceDays: 7));

        self::assertSame('2026-04-04T23:59:59+02:00', $standing->graceEndsAt->setTimezone(new \DateTimeZone('Europe/Paris'))->format(\DATE_ATOM));
    }

    private function subscription(?string $trialEndsAt = null, ?string $paidUntil = null, ?int $graceDays = null, ?UnpaidMode $unpaidMode = null, string $timezone = 'Africa/Tunis'): Subscription
    {
        $company = new Company('Acme', 'TN', 'TND', 'fr', $timezone, $this->now());
        $terms = new SubscriptionTerms(
            new BillingPeriod(1, PeriodUnit::Month),
            null === $trialEndsAt ? null : new \DateTimeImmutable($trialEndsAt),
            null === $paidUntil ? null : new \DateTimeImmutable($paidUntil),
            graceDays: $graceDays,
            unpaidMode: $unpaidMode,
        );

        return new Subscription($company, $terms, $this->now());
    }

    private function defaults(int $graceDays = 7, UnpaidMode $mode = UnpaidMode::ReadOnly): LicensingDefaults
    {
        return new LicensingDefaults($graceDays, $mode);
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW);
    }
}
