<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Support;

use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\SupportGrant;
use App\Tenancy\Domain\Repository\SupportGrantRepository;
use Psr\Clock\ClockInterface;

/**
 * Tells a company that the installation, not one of its owners, ended its « Accès support » on its way back to an older
 * release, and that it may be opened again. The older release has no words for it, so the next start of one that does
 * reads what was ended and tells it, each once and in a transaction of its own: one that fails keeps none of the others
 * waiting, and fails the start step that runs it once they are told.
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
        private PassFailures $failures,
        private Transactions $transactions,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return int how many ended grants were told
     *
     * @throws \Throwable the first that could not be told, after the others were
     */
    public function tell(): int
    {
        $told = 0;
        $failed = null;
        foreach ($this->grants->endedByTheInstallationUntold() as $id) {
            try {
                $told += $this->transactions->run(function () use ($id): int {
                    // Held: the API and the worker may both be starting.
                    $grant = $this->grants->lockedEndUntold($id);
                    if (null === $grant) {
                        return 0;
                    }
                    $grant->endTold($this->clock->now());
                    $this->grants->save($grant);
                    $this->notifications->publish(self::notice($grant));

                    return 1;
                });
            } catch (\Throwable $failure) {
                $failed ??= $failure;
                $this->failures->letGo($failure, 'The company of the support grant {grant} could not be told the installation ended it: {reason}', ['grant' => $id->toRfc4122()]);
            }
        }
        if (null !== $failed) {
            throw $failed;
        }

        return $told;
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
