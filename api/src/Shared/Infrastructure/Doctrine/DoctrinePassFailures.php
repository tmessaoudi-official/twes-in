<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use App\Shared\Application\Pass\PassFailures;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;

/**
 * A write the database refused closed the entity manager, which is opened again in place, so every service holding it
 * writes through the new one; one refused before writing leaves it open with the refused work still scheduled, and the
 * next flush would write or be refused for it.
 */
final readonly class DoctrinePassFailures implements PassFailures
{
    public function __construct(private EntityManagerInterface $entityManager, private ManagerRegistry $registry, private LoggerInterface $logger)
    {
    }

    public function letGo(\Throwable $failure, string $said, array $context = []): void
    {
        $this->say($failure, $said, $context);
        if ($this->entityManager->isOpen()) {
            $this->entityManager->clear();
        } else {
            $this->registry->resetManager();
        }
    }

    public function say(\Throwable $failure, string $said, array $context = []): void
    {
        $this->logger->error($said, [...$context, 'reason' => $failure->getMessage(), 'exception' => $failure]);
    }
}
