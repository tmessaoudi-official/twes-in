<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Audit\Domain\Model\AuditLog;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Refuses every flush writing a journal entry the case names, as a check made at the flush refuses a record changed
 * since it was read: the work stays in the entity manager, which stays open, unless the case has it closed, as a
 * statement the database refused leaves it.
 */
final class RefusedFlush
{
    public const string SAID = 'This flush is refused.';

    /** @param \Closure(AuditLog): bool $refused */
    public function __construct(private readonly \Closure $refused, private readonly bool $closing = false)
    {
    }

    /** Refuses the first entry of that action, each time it is written, and no other. */
    public static function ofTheFirst(string $action): self
    {
        $first = null;

        return new self(static function (AuditLog $entry) use ($action, &$first): bool {
            if ($action === $entry->getAction()) {
                $first ??= $entry->getId();
            }

            return $entry->getId() === $first;
        });
    }

    /** Refuses while the work runs, and no longer. */
    public function during(EntityManagerInterface $entityManager, callable $work): mixed
    {
        $events = $entityManager->getEventManager();
        $events->addEventListener(Events::onFlush, $this);
        try {
            return $work();
        } finally {
            $events->removeEventListener(Events::onFlush, $this);
        }
    }

    public function onFlush(OnFlushEventArgs $flush): void
    {
        foreach ($flush->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof AuditLog && ($this->refused)($entity)) {
                if ($this->closing) {
                    $flush->getObjectManager()->close();
                }

                throw new \RuntimeException(self::SAID);
            }
        }
    }
}
