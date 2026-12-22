<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Realtime;

use App\Shared\Application\RealtimeCuts;
use App\Shared\Application\RealtimePublisher;
use App\Shared\Application\RealtimeSessions;
use App\Shared\Infrastructure\Doctrine\StagedUntilCommit;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Holds whose connections to close until the outermost unit of work commits, then closes each subject once: a
 * session's, or every session of an account, read then, with the account's own for a token asked with no session. A
 * cut asked outside such a unit, or in one rolled back, the unit around it committing or not, closes nothing.
 */
final class StagedRealtimeCuts implements RealtimeCuts, StagedUntilCommit, ResetInterface
{
    /**
     * What each open level asked to close, the innermost last: the accounts to close whole, by id, and the subjects of
     * the sessions to close alone.
     *
     * @var list<array{accounts: array<string, Uuid>, sessions: array<string, true>}>
     */
    private array $levels = [];

    public function __construct(private readonly RealtimePublisher $publisher, private readonly RealtimeSessions $recorded)
    {
    }

    public function cut(Uuid $userId): void
    {
        if ([] === $this->levels) {
            return;
        }
        $this->levels[\count($this->levels) - 1]['accounts'][$userId->toRfc4122()] = $userId;
    }

    public function cutSession(Uuid $userId, Uuid $sessionId): void
    {
        if ([] === $this->levels) {
            return;
        }
        $this->levels[\count($this->levels) - 1]['sessions'][RealtimeSubjects::of($userId, $sessionId)] = true;
    }

    public function begin(): void
    {
        $this->levels[] = ['accounts' => [], 'sessions' => []];
    }

    public function commit(): void
    {
        $level = array_pop($this->levels);
        if (null === $level) {
            return;
        }
        if ([] !== $this->levels) {
            $outer = \count($this->levels) - 1;
            $this->levels[$outer]['accounts'] += $level['accounts'];
            $this->levels[$outer]['sessions'] += $level['sessions'];

            return;
        }
        $subjects = [];
        // Read once the unit committed: the sessions an account holds then are those whose connections may be open.
        foreach ($level['accounts'] as $userId) {
            $subjects[RealtimeSubjects::of($userId, null)] = true;
            foreach ($this->recorded->of($userId) as $sessionId) {
                $subjects[RealtimeSubjects::of($userId, $sessionId)] = true;
            }
        }
        $subjects += $level['sessions'];
        foreach (array_keys($subjects) as $subject) {
            $this->publisher->disconnect($subject);
        }
    }

    public function rollBack(): void
    {
        array_pop($this->levels);
    }

    public function reset(): void
    {
        $this->levels = [];
    }
}
