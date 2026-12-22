<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Support;

use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\SupportGrant;
use App\Tenancy\Domain\Repository\SupportGrantRepository;
use Psr\Clock\ClockInterface;

/**
 * Tells a company that the installation, not one of its owners, ended its « Accès support » on its way back to an older
 * release, and that it may be opened again. The older release has no words for it, so the next start of one that does
 * reads what was ended and tells it, each once.
 */
final readonly class TellGrantsEndedByTheInstallation
{
    /** The payload's field saying who ended it when it was no owner, and its words: the operator named, or gone since. */
    public const string CAUSE = 'cause';
    public const string INSTALLATION = 'installation';
    public const string INSTALLATION_UNNAMED = 'installation_unnamed';

    public function __construct(
        private SupportGrantRepository $grants,
        private Notifications $notifications,
        private Transactions $transactions,
        private ClockInterface $clock,
    ) {
    }

    /** @return int how many ended grants were told */
    public function tell(): int
    {
        return $this->transactions->run(function (): int {
            $ended = $this->grants->endedByTheInstallationUntold();
            foreach ($ended as $grant) {
                $grant->endTold($this->clock->now());
                $this->grants->save($grant);
                $this->notifications->publish(self::notice($grant));
            }

            return \count($ended);
        });
    }

    private static function notice(SupportGrant $grant): Notification
    {
        $company = $grant->getCompany();
        $operator = $grant->getOperator();

        return new Notification('company:'.$company->getId()->toRfc4122(), ManageSupportAccess::ENDED, [
            'company' => $company->getName(),
            self::CAUSE => null === $operator ? self::INSTALLATION_UNNAMED : self::INSTALLATION,
            'operator' => $operator?->getDisplayName(),
            'until' => $grant->getEndsAt()->setTimezone(new \DateTimeZone($company->getTimezone()))->format('Y-m-d H:i'),
        ]);
    }
}
