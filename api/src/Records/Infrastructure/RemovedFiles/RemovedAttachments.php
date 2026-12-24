<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Infrastructure\RemovedFiles;

use App\Files\Application\Attachments;
use App\Records\Application\RemovedFiles\RemovedFile;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The attachments a kind of record had taken off, as the bin lists them, for the modules whose records keep attachments:
 * each names how its records read and the route of its own restore.
 */
final readonly class RemovedAttachments
{
    public function __construct(private Attachments $attachments, private UrlGeneratorInterface $urls)
    {
    }

    /**
     * @param string                                       $route  the record's own restore, taking companyId, the record's id under $parentParameter, and attachmentId
     * @param callable(list<Uuid>): array<string, ?string> $labels how each record still there reads, by id (RFC 4122); a record left out is gone, its file going back with it
     *
     * @return list<RemovedFile>
     */
    public function stillUndoable(Company $company, string $entityType, \DateTimeImmutable $now, \DateInterval $window, string $kind, string $route, string $parentParameter, callable $labels): array
    {
        $removed = $this->attachments->stillUndoable($company, $entityType, $now, $window);
        if ([] === $removed) {
            return [];
        }
        $parents = [];
        foreach ($removed as $attachment) {
            $parents[$attachment->getEntityId()->toRfc4122()] = $attachment->getEntityId();
        }
        $read = $labels(array_values($parents));
        $files = [];
        foreach ($removed as $attachment) {
            $parent = $attachment->getEntityId()->toRfc4122();
            $removedAt = $attachment->getRemovedAt();
            $undoableUntil = $attachment->getUndoableUntil($window);
            if (!\array_key_exists($parent, $read) || null === $removedAt || null === $undoableUntil) {
                continue;
            }
            $files[] = new RemovedFile($attachment->getId(), $kind, $attachment->getFile()->getOriginalName(), $attachment->getEntityId(), $read[$parent], $removedAt, $undoableUntil, $this->urls->generate($route, [
                'companyId' => $company->getId()->toRfc4122(),
                $parentParameter => $parent,
                'attachmentId' => $attachment->getId()->toRfc4122(),
            ]));
        }

        return $files;
    }
}
