<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use ApiPlatform\Metadata\Exception\ProblemExceptionInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * API Platform words the errors of its own routes alone; on a plain controller's, Symfony writes the body, without the
 * problem's type nor a refusal's reasons, so a screen can neither send a busy request again nor say what happened. A
 * problem thrown on any route is handed to the one renderer here. Any other error keeps the answer it had, and so does
 * a link the browser follows itself, where a person reads a page. After whatever turns a failure into its problem and
 * after Symfony logs it, just before API Platform asks whether the route is its own (-96).
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: -95)]
final class ProblemsOnEveryRouteListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if ($event->getThrowable() instanceof ProblemExceptionInterface && 'html' !== $request->getPreferredFormat(null)) {
            $request->attributes->set('_api_respond', true);
        }
    }
}
