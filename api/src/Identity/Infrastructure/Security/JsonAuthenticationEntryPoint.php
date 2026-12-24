<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Application\Session\WhatEndedSession;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * An API answers "401, sign in" as JSON; it never redirects to a login page. A session ended by a new password or by
 * the account's deletion says so, since that write's own answer may have been lost (WhatEndedSession).
 */
final readonly class JsonAuthenticationEntryPoint implements AuthenticationEntryPointInterface
{
    public function __construct(private WhatEndedSession $whatEnded)
    {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        // The cookie as sent: the session it named has been given up by now, and its id with it.
        $held = $request->hasSession() ? $request->cookies->getString($request->getSession()->getName()) : '';
        $end = '' === $held ? null : $this->whatEnded->of($held);
        $said = array_filter(['done' => $end?->done, 'finalAt' => $end?->finalAt?->format(\DATE_ATOM)]);

        return new JsonResponse(['error' => 'authentication_required', ...$said], Response::HTTP_UNAUTHORIZED);
    }
}
