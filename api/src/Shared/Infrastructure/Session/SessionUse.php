<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Session;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Marks a request that used something its session proves, whose moment the session must remember. A request that only
 * reads otherwise writes nothing back (PostgresSessionHandler), and what is held for as long as it is used would end
 * while someone reads.
 */
final class SessionUse
{
    private const string NOTED = '_session_use_noted';

    public static function note(RequestStack $requests): void
    {
        $requests->getMainRequest()?->attributes->set(self::NOTED, true);
    }

    public static function isNoted(RequestStack $requests): bool
    {
        return true === $requests->getMainRequest()?->attributes->get(self::NOTED);
    }
}
