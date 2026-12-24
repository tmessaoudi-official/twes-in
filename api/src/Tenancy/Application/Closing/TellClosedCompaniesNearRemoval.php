<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Closing;

use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\CompanyRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * Tells a closed company's owners, some days before the night it is removed with everything it holds, while its books
 * can still be taken: years pass between the closing and that night, and nothing else would remind them. Each company is
 * told once; one whose last day kept is already past goes that night untold, since nothing can be taken by then.
 * Each is told in a transaction of its own: one that fails waits for the next run and keeps none of the others waiting.
 */
final readonly class TellClosedCompaniesNearRemoval
{
    public const string REMOVAL_NEAR = 'company.removal_near';

    public function __construct(
        private CompanyRepository $companies,
        private Notifications $notifications,
        private PassFailures $failures,
        private Transactions $transactions,
        private ClockInterface $clock,
        #[Autowire(param: 'app.company.removal_notice_days')]
        private int $noticeDays,
    ) {
    }

    /** @return int how many companies' owners were told */
    public function handle(): int
    {
        $now = $this->clock->now();
        $today = new \DateTimeImmutable($now->format('Y-m-d'));
        $told = 0;
        foreach (array_map(static fn (Company $company): Uuid => $company->getId(), $this->companies->closedDownNearingRemoval($today, $today->modify(\sprintf('+%d days', $this->noticeDays)))) as $companyId) {
            try {
                $told += $this->transactions->run(fn (): bool => $this->tell($companyId, $now)) ? 1 : 0;
            } catch (\Throwable $failure) {
                $this->failures->letGo($failure, 'The closed company {company} could not be told it is soon removed: {reason}', ['company' => $companyId->toRfc4122()]);
            }
        }

        return $told;
    }

    /** Whether it was told, the company read again and held: its owner may have opened it again meanwhile. */
    private function tell(Uuid $companyId, \DateTimeImmutable $now): bool
    {
        $company = $this->companies->lockedOfId($companyId);
        $retainUntil = $company?->getRetainUntil();
        if (null === $company || null === $retainUntil || !$company->isClosedDown()) {
            return false;
        }
        $this->companies->removalTold($company, $now);
        // Told to whom the company chose, its owners unless it widened that.
        $this->notifications->publish(new Notification(
            'company:'.$companyId->toRfc4122(),
            self::REMOVAL_NEAR,
            ['company' => $company->getName(), 'retain_until' => $retainUntil->format('Y-m-d')],
        ));

        return true;
    }
}
