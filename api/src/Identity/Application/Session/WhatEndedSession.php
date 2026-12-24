<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Session;

use App\Identity\Domain\Repository\UserSessionRepository;

/**
 * Whether a session was ended by a new password or by the account's deletion. Such a write leaves nobody signed in to
 * ask what became of it, so one whose answer was lost would read as a session that merely ended. Only whoever still holds
 * the ended session's id is told, and only what its account did at the very moment it ended.
 */
final readonly class WhatEndedSession
{
    public function __construct(private UserSessionRepository $sessions)
    {
    }

    public function of(string $sessionId): ?SessionEnd
    {
        $session = $this->sessions->ofSessionId($sessionId);
        $endedAt = $session?->getRevokedAt();
        if (null === $session || null === $endedAt) {
            return null;
        }
        $user = $session->getUser();
        if (self::sameMoment($user->getDeletionRequestedAt(), $endedAt)) {
            return new SessionEnd(SessionEnd::ACCOUNT_DELETION, $user->getDeletionFinalAt());
        }

        return self::sameMoment($user->getPasswordChangedAt(), $endedAt) ? new SessionEnd(SessionEnd::PASSWORD_CHANGED) : null;
    }

    /** Both are written with one reading of the clock, and kept to the second. */
    private static function sameMoment(?\DateTimeImmutable $done, \DateTimeImmutable $endedAt): bool
    {
        return null !== $done && $done->getTimestamp() === $endedAt->getTimestamp();
    }
}
