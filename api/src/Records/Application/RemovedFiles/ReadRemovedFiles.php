<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application\RemovedFiles;

use App\Records\Application\RecordsUndoWindow;
use App\Tenancy\Domain\Model\Company;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The files taken off records and still offered back, newest first: each for the company's undo window as it was when it
 * was taken off, as a delete keeps its own, so a change of the window moves none already offered. Past it the file stays
 * where its owner keeps it and is no longer offered here.
 */
final readonly class ReadRemovedFiles
{
    /** @var list<DeclaresRemovedFiles> */
    private array $owners;

    /** @param iterable<DeclaresRemovedFiles> $owners */
    public function __construct(
        #[AutowireIterator('app.record.removed_files')]
        iterable $owners,
        private RecordsUndoWindow $window,
        private ClockInterface $clock,
    ) {
        $this->owners = array_values([...$owners]);
        $kinds = \array_map(static fn (DeclaresRemovedFiles $owner): string => $owner->kind(), $this->owners);
        if (\count($kinds) !== \count(array_unique($kinds))) {
            throw new \LogicException('Two modules declare removed files of one kind.');
        }
    }

    /** @return list<DeclaresRemovedFiles> */
    public function owners(): array
    {
        return $this->owners;
    }

    /**
     * @param list<DeclaresRemovedFiles> $owners those the person may put back
     *
     * @return list<RemovedFile>
     */
    public function pending(Company $company, array $owners): array
    {
        if ([] === $owners) {
            return [];
        }
        $window = $this->window->undoableFor($company);
        $now = $this->clock->now();
        $files = [];
        foreach ($owners as $owner) {
            $files = [...$files, ...$owner->stillUndoable($company, $now, $window)];
        }
        usort($files, static fn (RemovedFile $a, RemovedFile $b): int => [$b->removedAt, $b->id->toRfc4122()] <=> [$a->removedAt, $a->id->toRfc4122()]);

        return $files;
    }
}
