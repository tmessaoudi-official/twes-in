<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Http\AccessMapInterface;

/**
 * What security.yaml's `access_control` opens to a browser signed in to nothing. A hold on a sign-in (the customer
 * screen's, a second factor still to enrol) lets it through: refusing it keeps nothing from anyone, and leaves the held
 * page without the legal pages, the installation's own words or a way to report its errors. Read from the firewall's
 * own map, so a path opened there is never forgotten here.
 */
final readonly class PublicPaths
{
    public function __construct(#[Autowire(service: 'security.access_map')] private AccessMapInterface $accessMap)
    {
    }

    public function holds(Request $request): bool
    {
        return [AuthenticatedVoter::PUBLIC_ACCESS] === $this->accessMap->getPatterns($request)[0];
    }
}
