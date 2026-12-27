<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Unit\Licensing\Domain;

use App\Licensing\Domain\Exception\InvalidPayment;
use App\Licensing\Domain\Model\PaymentDeclaration;
use App\Licensing\Domain\Model\Subscription;
use App\Licensing\Domain\ValueObject\Access;
use App\Licensing\Domain\ValueObject\BillingPeriod;
use App\Licensing\Domain\ValueObject\DeclarationStatus;
use App\Licensing\Domain\ValueObject\DeclaredPayment;
use App\Licensing\Domain\ValueObject\LicensingDefaults;
use App\Licensing\Domain\ValueObject\PaymentMethod;
use App\Licensing\Domain\ValueObject\PeriodUnit;
use App\Licensing\Domain\ValueObject\Stage;
use App\Licensing\Domain\ValueObject\SubscriptionTerms;
use App\Licensing\Domain\ValueObject\UnpaidMode;
use App\Tenancy\Domain\Model\Company;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(PaymentDeclaration::class)]
#[CoversClass(DeclaredPayment::class)]
#[CoversClass(Subscription::class)]
final class PaymentDeclarationTest extends TestCase
{
    private const string NOW = '2026-09-17T12:00:00+00:00';

    public function testADeclaredPaymentWaitsForTheOperatorsDecision(): void
    {
        $declaration = $this->declaration();

        self::assertSame(DeclarationStatus::Declared, $declaration->getStatus());
        self::assertTrue($declaration->isOpen());
        self::assertSame('600.000', $declaration->getAmount());
        self::assertNull($declaration->getDecidedAt());
    }

    public function testConfirmingRecordsWhoDecidedAndWhen(): void
    {
        $declaration = $this->declaration();
        $operator = Uuid::v7();
        $later = new \DateTimeImmutable('2026-09-18T09:00:00+00:00');

        $declaration->confirm($operator, $later, ' reçu en main propre ', 3);

        self::assertSame(DeclarationStatus::Confirmed, $declaration->getStatus());
        self::assertFalse($declaration->isOpen());
        self::assertSame($operator, $declaration->getDecidedBy());
        self::assertSame($later, $declaration->getDecidedAt());
        self::assertSame('reçu en main propre', $declaration->getDecisionNote());
        self::assertSame(3, $declaration->getPeriodsCovered());
    }

    public function testItsCompanyTakesItBackOnce(): void
    {
        $declaration = $this->declaration();
        $member = Uuid::v7();
        $later = new \DateTimeImmutable('2026-09-18T09:00:00+00:00');

        $declaration->withdraw($member, $later);

        self::assertSame(DeclarationStatus::Withdrawn, $declaration->getStatus());
        self::assertFalse($declaration->isOpen());
        self::assertSame($member, $declaration->getDecidedBy());
        self::assertSame($later, $declaration->getDecidedAt());
        $this->expectException(InvalidPayment::class);
        $declaration->confirm(Uuid::v7(), $later, null, 1);
    }

    /** Taken back and declared again, a payment never holds the company open for longer than declared once. */
    public function testOnlyAWithdrawnDeclarationMadeSinceTheLapseHandsItsHoldOn(): void
    {
        $before = new \DateTimeImmutable(self::NOW)->modify('-1 day');
        $after = new \DateTimeImmutable(self::NOW)->modify('+1 day');
        $withdrawn = $this->declaration();
        self::assertNull($withdrawn->holdHandedOn($before), 'it still waits');
        $withdrawn->withdraw(Uuid::v7(), $after);
        $rejected = $this->declaration();
        $rejected->reject(Uuid::v7(), $after, null);

        self::assertEquals(new \DateTimeImmutable(self::NOW), $withdrawn->holdHandedOn($before));
        self::assertNull($withdrawn->holdHandedOn($after), 'the time paid for ended since');
        self::assertNull($rejected->holdHandedOn($before), 'an operator answered it');
    }

    public function testADecidedDeclarationIsNotDecidedAgain(): void
    {
        $declaration = $this->declaration();
        $declaration->reject(Uuid::v7(), new \DateTimeImmutable(), null);

        $this->expectException(InvalidPayment::class);
        $declaration->confirm(Uuid::v7(), new \DateTimeImmutable(), null, 1);
    }

    /** @return iterable<string, array{\Closure(): mixed}> */
    public static function refusedPayments(): iterable
    {
        yield 'no amount at all' => [static fn () => new DeclaredPayment('', 'TND', PaymentMethod::Cash, new \DateTimeImmutable(self::NOW), null, null)];
        yield 'an amount that is none' => [static fn () => new DeclaredPayment('60,5', 'TND', PaymentMethod::Cash, new \DateTimeImmutable(self::NOW), null, null)];
        yield 'nothing paid' => [static fn () => new DeclaredPayment('0', 'TND', PaymentMethod::Cash, new \DateTimeImmutable(self::NOW), null, null)];
        yield 'a currency that is no code' => [static fn () => new DeclaredPayment('600.000', 'dinar', PaymentMethod::Cash, new \DateTimeImmutable(self::NOW), null, null)];
        yield 'an amount ending in a new line' => [static fn () => new DeclaredPayment("600.000\n", 'TND', PaymentMethod::Cash, new \DateTimeImmutable(self::NOW), null, null)];
        yield 'a currency ending in a new line' => [static fn () => new DeclaredPayment('600.000', "TND\n", PaymentMethod::Cash, new \DateTimeImmutable(self::NOW), null, null)];
    }

    /** @param \Closure(): mixed $build */
    #[DataProvider('refusedPayments')]
    public function testAPaymentThatCannotBeTrueIsRefused(\Closure $build): void
    {
        $this->expectException(InvalidPayment::class);
        $build();
    }

    public function testAnUnpaidCompanyStaysOpenWhileADeclaredPaymentWaits(): void
    {
        $subscription = $this->subscription(paidUntil: '2026-09-01T00:00:00+00:00', holdDays: 7);
        $now = new \DateTimeImmutable(self::NOW);
        $defaults = new LicensingDefaults(3, UnpaidMode::Locked, 7);

        $unpaid = $subscription->standingAt($now, $defaults);
        self::assertSame(Stage::Unpaid, $unpaid->stage);

        $held = $subscription->standingAt($now, $defaults, new \DateTimeImmutable('2026-09-15T08:00:00+00:00'));
        self::assertSame(Stage::Held, $held->stage);
        self::assertSame(Access::Full, $held->access);
        self::assertSame(5, $held->daysLeft);

        // A declaration older than the hold no longer keeps the company open: the operator never decided.
        $stale = $subscription->standingAt($now, $defaults, new \DateTimeImmutable('2026-09-01T08:00:00+00:00'));
        self::assertSame(Stage::Unpaid, $stale->stage);
        self::assertSame(Access::Locked, $stale->access);
    }

    public function testAHoldOfZeroDaysHoldsNothingEvenAtTheInstantThePaymentIsDeclared(): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        $defaults = new LicensingDefaults(3, UnpaidMode::Locked, 7);

        $ownZero = $this->subscription(paidUntil: '2026-09-01T00:00:00+00:00', holdDays: 0)->standingAt($now, $defaults, $now);
        self::assertSame(Stage::Unpaid, $ownZero->stage, 'its own hold of zero days');
        self::assertSame(Access::Locked, $ownZero->access);

        $platformZero = $this->subscription(paidUntil: '2026-09-01T00:00:00+00:00')->standingAt($now, new LicensingDefaults(3, UnpaidMode::Locked, 0), $now);
        self::assertSame(Stage::Unpaid, $platformZero->stage, 'the platform\'s hold of zero days');

        $oneDay = $this->subscription(paidUntil: '2026-09-01T00:00:00+00:00', holdDays: 1)->standingAt($now->modify('+1 day'), $defaults, $now);
        self::assertSame(Stage::Held, $oneDay->stage, 'a hold of one day still holds its last instant');
    }

    /** A hold of one day ends at the declaration's hour the next day on the company's clock, summer time or not. */
    public function testAHoldCountsDaysOnTheCompanysCalendar(): void
    {
        $subscription = $this->subscription(paidUntil: '2026-03-01T00:00:00+00:00', holdDays: 1, timezone: 'Europe/Paris');
        $defaults = new LicensingDefaults(3, UnpaidMode::Locked, 7);
        // Declared on 28 March at noon in Paris; summer time starts on the 29th, so the hold ends at 10:00 UTC.
        $declaredAt = new \DateTimeImmutable('2026-03-28T11:00:00+00:00');

        self::assertSame(Stage::Held, $subscription->standingAt(new \DateTimeImmutable('2026-03-29T10:00:00+00:00'), $defaults, $declaredAt)->stage);
        self::assertSame(Stage::Unpaid, $subscription->standingAt(new \DateTimeImmutable('2026-03-29T10:30:00+00:00'), $defaults, $declaredAt)->stage);
    }

    public function testADeclarationChangesNothingWhileTheSubscriptionIsStillCovered(): void
    {
        $subscription = $this->subscription(paidUntil: '2026-12-31T00:00:00+00:00');

        $standing = $subscription->standingAt(new \DateTimeImmutable(self::NOW), new LicensingDefaults(7, UnpaidMode::ReadOnly, 7), new \DateTimeImmutable(self::NOW));

        self::assertSame(Stage::Paid, $standing->stage);
    }

    public function testConfirmingAPaymentCarriesTheCoveredTimeForwardByWholePeriods(): void
    {
        // The last second of 30 September in Tunis, as an operator's terms store it.
        $subscription = $this->subscription(paidUntil: '2026-09-30T22:59:59+00:00');

        $subscription->coverPeriods(2, new \DateTimeImmutable(self::NOW));

        self::assertSame('2026-11-30T22:59:59+00:00', $subscription->getTerms()->paidUntil?->format(\DATE_ATOM));
    }

    /**
     * Months are counted on the company's calendar: paid at 00:28 on 1 December in Tunis, still 30 November in UTC, two
     * months reach 1 February, not 31 January.
     */
    public function testPeriodsAreCountedOnTheCompanysCalendarNotUtcs(): void
    {
        $subscription = $this->subscription(paidUntil: '2026-06-17T12:00:00+00:00');

        $subscription->coverPeriods(2, new \DateTimeImmutable('2026-11-30T23:28:00+00:00'));

        self::assertSame('2027-02-01T23:59:59+01:00', $subscription->getTerms()->paidUntil?->setTimezone(new \DateTimeZone('Africa/Tunis'))->format(\DATE_ATOM));
    }

    /** A covered day's last second in Paris stays that day's last second across a change of summer time. */
    public function testACoveredDaysEndStaysItsEndAcrossSummerTime(): void
    {
        // 28 February, 23:59:59 in Paris (winter time).
        $subscription = $this->subscription(paidUntil: '2026-02-28T22:59:59+00:00', timezone: 'Europe/Paris');

        $subscription->coverPeriods(2, new \DateTimeImmutable('2026-02-01T12:00:00+00:00'));

        self::assertSame('2026-04-28T23:59:59+02:00', $subscription->getTerms()->paidUntil?->setTimezone(new \DateTimeZone('Europe/Paris'))->format(\DATE_ATOM));
    }

    public function testCoveringFromTodayWhenTheCoveredTimeIsLongPast(): void
    {
        // Paying one month after three unpaid months buys the month ahead, never a month already gone.
        $subscription = $this->subscription(paidUntil: '2026-06-17T12:00:00+00:00');

        $subscription->coverPeriods(1, new \DateTimeImmutable(self::NOW));

        // The whole of the last day paid for, as terms typed by an operator cover theirs: 23:59:59 in Tunis.
        self::assertSame('2026-10-17T22:59:59+00:00', $subscription->getTerms()->paidUntil?->format(\DATE_ATOM));
    }

    private function declaration(): PaymentDeclaration
    {
        $company = new Company('Acme', 'TN', 'TND', 'fr', 'Africa/Tunis', new \DateTimeImmutable());
        $payment = new DeclaredPayment('600.000', 'TND', PaymentMethod::Cash, new \DateTimeImmutable('2026-09-16T00:00:00+00:00'), 'REC-12', null);

        return new PaymentDeclaration($company, $payment, Uuid::v7(), new \DateTimeImmutable(self::NOW));
    }

    private function subscription(?string $paidUntil = null, ?int $holdDays = null, string $timezone = 'Africa/Tunis'): Subscription
    {
        $company = new Company('Acme', 'TN', 'TND', 'fr', $timezone, new \DateTimeImmutable());
        $terms = new SubscriptionTerms(
            new BillingPeriod(1, PeriodUnit::Month),
            null,
            null === $paidUntil ? null : new \DateTimeImmutable($paidUntil),
            holdDays: $holdDays,
        );

        return new Subscription($company, $terms, new \DateTimeImmutable(self::NOW));
    }
}
