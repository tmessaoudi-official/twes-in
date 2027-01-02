<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Application;

use App\Licensing\Domain\Model\Subscription;
use App\Licensing\Domain\Repository\PaymentDeclarationRepository;
use App\Licensing\Domain\Repository\SubscriptionRepository;
use App\Licensing\Domain\ValueObject\Stage;
use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * Tells a company's owners, some days before the time they paid for (or their trial) ends, until when access stays
 * whole and where to declare a payment: nobody watches that date, and the restriction would otherwise be the first they
 * hear of it. Each end is told once; paying moves the end, which is told again when it nears. A company whose payment
 * already waits for the operator, or that is past its lock, or that is not open, is not told. Each is told in a
 * transaction of its own: one that fails waits for the next run and keeps none of the others waiting.
 */
final readonly class TellLapsingSubscriptions
{
    public const string LAPSING = 'subscription.lapsing';

    public function __construct(
        private SubscriptionRepository $subscriptions,
        private PaymentDeclarationRepository $declarations,
        private CompanyStandings $standings,
        private Notifications $notifications,
        private PassFailures $failures,
        private Transactions $transactions,
        private ClockInterface $clock,
        #[Autowire(param: 'app.subscription.lapse_notice_days')]
        private int $noticeDays,
    ) {
    }

    /** @return int how many companies' owners were told */
    public function handle(): int
    {
        $by = $this->clock->now()->modify(\sprintf('+%d days', $this->noticeDays));
        $told = 0;
        foreach (\array_map(static fn (Subscription $subscription): Uuid => $subscription->getCompany()->getId(), $this->subscriptions->coveredBy($by)) as $companyId) {
            try {
                $told += $this->transactions->run(fn (): bool => $this->tell($companyId, $by)) ? 1 : 0;
            } catch (\Throwable $failure) {
                $this->failures->letGo($failure, 'The company {company} could not be told its subscription is about to end: {reason}', ['company' => $companyId->toRfc4122()]);
            }
        }

        return $told;
    }

    /** Whether it was told, its subscription read again and held: paying meanwhile moves the end. */
    private function tell(Uuid $companyId, \DateTimeImmutable $by): bool
    {
        $subscription = $this->subscriptions->lockedOfCompany($companyId);
        if (null === $subscription) {
            return false;
        }
        $coveredUntil = $subscription->getTerms()->coveredUntil();
        if ($coveredUntil > $by || !$subscription->getCompany()->isActive() || $subscription->wasToldOfLapse($coveredUntil)) {
            return false;
        }
        $standing = $this->standings->standingOf($subscription);
        if (\in_array($standing->stage, [Stage::Held, Stage::Unpaid], true) || null !== $this->declarations->openOfCompany($companyId)) {
            return false;
        }

        $this->subscriptions->lapseTold($subscription, $coveredUntil);
        $company = $subscription->getCompany();
        $zone = new \DateTimeZone($company->getTimezone());
        // Told to whom the company chose, its owners unless it widened that.
        $this->notifications->publish(new Notification('company:'.$companyId->toRfc4122(), self::LAPSING, [
            'company' => $company->getName(),
            'covered_until' => $coveredUntil->setTimezone($zone)->format('Y-m-d'),
            'grace_until' => $standing->graceEndsAt->setTimezone($zone)->format('Y-m-d'),
        ]));

        return true;
    }
}
