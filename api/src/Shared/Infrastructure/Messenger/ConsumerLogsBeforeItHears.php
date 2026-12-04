<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Messenger;

use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A consumer writes one record through the worker's logger before it builds its worker. Its signal handler logs, and a
 * stop signal landing while the worker's first record loads Monolog's record class ran that handler inside the load:
 * the class was not declared yet, and the consumer Docker was stopping died with exit 1 and a trace instead of leaving
 * as a stopped worker. Before the worker exists the handler only marks the stop, so loading the path here closes that
 * window.
 */
#[AsEventListener(event: ConsoleEvents::COMMAND)]
#[WithMonologChannel('messenger')]
final readonly class ConsumerLogsBeforeItHears
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function __invoke(ConsoleCommandEvent $event): void
    {
        if ('messenger:consume' !== $event->getCommand()?->getName()) {
            return;
        }
        $this->logger->debug('The consumer is starting.');
    }
}
