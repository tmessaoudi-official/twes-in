<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Http;

use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Domain\Exception\PeriodClosed;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A document dated in closed books reaches the kernel from every route that numbers, pays or records one, none of which
 * catches it. It is answered here, once for all of them, as a violation on `closedPeriod` with its reason, so each
 * screen reads the same one and says it in words. No field of a form bears that name: the day refused is the
 * document's, a payment's or an expense's, and the page says it above its form. The bare 422 of `exception_to_status`
 * stays as the answer should this listener not run. Before API Platform renders it (-96), like `InvalidFilterListener`.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 16)]
final class PeriodClosedListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        for ($seen = $event->getThrowable(); null !== $seen; $seen = $seen->getPrevious()) {
            if ($seen instanceof PeriodClosed) {
                $event->setThrowable(DomainRule::refused('closedPeriod', $seen->getMessage(), 'period_closed', previous: $seen));

                return;
            }
        }
    }
}
