<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\DataHealth;

use App\DataHealth\Application\DataFinding;
use App\DataHealth\Application\DeclaresDataChecks;
use App\Shared\Infrastructure\Events\ListenerToRun;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Uid\Uuid;

/**
 * What a change set going in its outbox and the worker never did (docs/SPEC.md § 7, 2026-11-15 23:06): a listener whose
 * retries are spent is set aside on the failed transport, its effect missing (a stock movement, a PDF, a note marked
 * invoiced) while the change itself stands. Each one is counted per company and listener until it is retried
 * (`messenger:failed:retry`) or removed. Read through the receiver, as `messenger:failed:show` does: the message is
 * inside the serialized body, which only the transport's serializer reads.
 */
final readonly class EventListenerChecks implements DeclaresDataChecks
{
    public const string NOT_RUN = 'events.not_run';

    public function __construct(#[Autowire(service: 'messenger.transport.failed')] private TransportInterface $failed)
    {
    }

    public function dataChecks(): array
    {
        return [self::NOT_RUN];
    }

    public function findings(string $check): iterable
    {
        if (self::NOT_RUN !== $check) {
            throw new \LogicException(\sprintf('No domain event data check is named %s.', $check));
        }
        if (!$this->failed instanceof ListableReceiverInterface) {
            throw new \LogicException('The failed transport can no longer be listed; a listener set aside would never be found.');
        }
        /** @var array<string, array{?Uuid, string, int}> $counts */
        $counts = [];
        foreach ($this->failed->all() as $envelope) {
            $message = $envelope->getMessage();
            if (!$message instanceof ListenerToRun) {
                continue;
            }
            $company = property_exists($message->event, 'companyId') && $message->event->companyId instanceof Uuid ? $message->event->companyId : null;
            $key = ($company?->toRfc4122() ?? '').'|'.$message->listener;
            $counts[$key] = [$company, $message->listener, ($counts[$key][2] ?? 0) + 1];
        }
        ksort($counts);
        foreach ($counts as [$company, $listener, $count]) {
            yield new DataFinding(self::NOT_RUN, $company, \sprintf('%d runs of %s set aside once their retries were spent: retry them with messenger:failed:retry once their cause is fixed', $count, $listener));
        }
    }
}
