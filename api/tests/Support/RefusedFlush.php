<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Audit\Domain\Model\AuditLog;
use App\Files\Domain\Model\StoredFile;
use App\Inbox\Domain\Model\InboxItem;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Refuses every flush writing a journal entry, or a file's record, the case names, as a check made at the flush refuses a record changed
 * since it was read: the work stays in the entity manager, which stays open, unless the case has it closed, as a
 * statement the database refused leaves it.
 */
final class RefusedFlush
{
    public const string SAID = 'This flush is refused.';

    /** @param \Closure(AuditLog|StoredFile|InboxItem): bool $refused */
    public function __construct(private readonly \Closure $refused, private readonly bool $closing = false)
    {
    }

    /** Refuses the first entry of that action, each time it is written, and no other. */
    public static function ofTheFirst(string $action): self
    {
        $first = null;

        return new self(static function (AuditLog|StoredFile|InboxItem $entry) use ($action, &$first): bool {
            if ($entry instanceof AuditLog && $action === $entry->getAction()) {
                $first ??= $entry->getId();
            }

            return $entry->getId() === $first;
        });
    }

    /** Refuses the first notice of that kind, each time it is written, and no other. */
    public static function ofTheFirstNotice(string $type): self
    {
        $first = null;

        return new self(static function (AuditLog|StoredFile|InboxItem $notice) use ($type, &$first): bool {
            if ($notice instanceof InboxItem && $type === $notice->getType()) {
                $first ??= $notice->getId();
            }

            return $notice->getId() === $first;
        });
    }

    /** Refuses the first file recorded, each time it is written, and no other. */
    public static function ofTheFirstFile(): self
    {
        $first = null;

        return new self(static function (AuditLog|StoredFile|InboxItem $file) use (&$first): bool {
            if ($file instanceof StoredFile) {
                $first ??= $file->getId();
            }

            return $file->getId() === $first;
        });
    }

    /**
     * Refuses while the work runs, and no longer.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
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
            if (($entity instanceof AuditLog || $entity instanceof StoredFile || $entity instanceof InboxItem) && ($this->refused)($entity)) {
                if ($this->closing) {
                    $flush->getObjectManager()->close();
                }

                throw new \RuntimeException(self::SAID);
            }
        }
    }
}
