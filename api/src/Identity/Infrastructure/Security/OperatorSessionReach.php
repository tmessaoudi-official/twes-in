<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Shared\Infrastructure\Http\ShopNetwork;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\CheckRefreshedUserEvent;

/**
 * `UserChecker` refuses an operator's sign-in from outside a shop's network; this holds the session to the same rule at
 * each request reading it, so one begun inside and carried or copied out is signed out, whatever path it asks for: an
 * operator also holds operations outside /api/platform, and what a support grant opens. The request goes on
 * unauthenticated, so a public page still answers and signing in again says why it is refused.
 */
#[AsEventListener]
final readonly class OperatorSessionReach
{
    public function __construct(private ShopNetwork $network)
    {
    }

    public function __invoke(CheckRefreshedUserEvent $event): void
    {
        $user = $event->getRefreshedUser();
        if ($user instanceof SecurityUser && $user->isPlatformOperator() && $this->network->outside()) {
            $event->setUserChanged(true);
        }
    }
}
