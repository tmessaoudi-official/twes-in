<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Judges the readings against their limits and names every check that fails, so an alert says what broke rather than
 * that something did.
 */
final readonly class DeepHealth
{
    public function __construct(
        #[Autowire('%app.health.oldest_waiting_seconds%')] private int $oldestWaitingLimit,
        #[Autowire('%app.health.disk_free_minimum%')] private float $diskFreeMinimum,
    ) {
    }

    /**
     * A start step that failed is named without failing the installation: the server runs without it and tries it again at
     * its next start. The script updating a shop, which may be an older release's, takes back a release that fails here.
     *
     * @return array{ok: bool, failing: list<string>, readings: array{failedMessages: int, oldestWaitingSeconds: ?int, diskFree: float, archiving: string, failedStartSteps: list<string>}}
     */
    public function judge(HealthReadings $readings): array
    {
        $failing = [];
        if ($readings->failedMessages > 0) {
            $failing[] = 'failedMessages';
        }
        if (null !== $readings->oldestWaitingSeconds && $readings->oldestWaitingSeconds > $this->oldestWaitingLimit) {
            $failing[] = 'oldestWaiting';
        }
        if ($readings->diskFree < $this->diskFreeMinimum) {
            $failing[] = 'diskFree';
        }
        if (!\in_array($readings->archiving, [Archiving::NotExpected, Archiving::Working], true)) {
            $failing[] = 'archiving';
        }
        $ok = [] === $failing;
        if ([] !== $readings->failedStartSteps) {
            $failing[] = 'startSteps';
        }

        return [
            'ok' => $ok,
            'failing' => $failing,
            'readings' => [
                'failedMessages' => $readings->failedMessages,
                'oldestWaitingSeconds' => $readings->oldestWaitingSeconds,
                'diskFree' => $readings->diskFree,
                'archiving' => $readings->archiving->value,
                'failedStartSteps' => $readings->failedStartSteps,
            ],
        ];
    }
}
