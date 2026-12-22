<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use App\Shared\Domain\Service\StorableText;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A text the database cannot hold (`StorableText`) is refused here, once for every address and every body, on the field
 * or the filter carrying it: no resource, controller or setting declares it. The formats a body can hold it in are the
 * JSON ones, whose escape is looked for before anything is decoded, and a form's own fields. After the firewall, so a
 * stranger is still told to sign in, and before what reads the request (5), so no submission is claimed for it.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 6)]
final class UnstorableTextListener
{
    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !str_starts_with(RoutedPath::of($request), '/api/')) {
            return;
        }
        $filter = self::filterOf($request);
        $field = null === $filter ? StorableText::firstRefused(self::bodyOf($request)) : null;
        if (null === $filter && null === $field) {
            return;
        }
        // A plain controller's route answers it as a resource's does: a violation its screen reads.
        $request->attributes->set('_api_respond', true);

        throw null === $filter ? DomainRule::refused((string) $field, 'This text holds a character that cannot be kept.', 'invalid_value') : DomainRule::refused($filter, 'This filter holds a character no text has.', 'filter_refused');
    }

    /** A filter as the address names it, `movedAt[from]`; one of several values, `kind[]`, by its name alone. */
    private static function filterOf(Request $request): ?string
    {
        foreach ($request->query->all() as $name => $given) {
            if (\is_array($given) && !array_is_list($given)) {
                foreach ($given as $end => $value) {
                    if (null !== StorableText::firstRefused($value)) {
                        return StorableText::holds((string) $end) ? $name.'['.$end.']' : (string) $name;
                    }
                }
            } elseif (null !== StorableText::firstRefused($given)) {
                return (string) $name;
            }
        }

        return null;
    }

    private static function bodyOf(Request $request): mixed
    {
        if ($request->isMethodSafe()) {
            return null;
        }
        $body = $request->getContent();

        return str_contains($body, '\u0000') ? json_decode($body, true) : $request->request->all();
    }
}
