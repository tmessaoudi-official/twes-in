<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Erasure\Infrastructure;

use App\Erasure\Application\ErasedRows;
use App\Erasure\Application\ErasureReference;

/**
 * The steps of an erasure in the order their rows are picked: a step after the step its rows belong to, and after every
 * step erasing a table whose rows keep its own or have them archived (the invoices that keep the quotes they name are
 * picked before the quotes). They are written in another order, what the database's own keys ask: see written().
 */
final readonly class ErasurePlan
{
    /** @var list<ErasedRows> */
    public array $steps;

    /**
     * @param list<ErasedRows>       $steps
     * @param list<ErasureReference> $references
     */
    public function __construct(array $steps, public array $references)
    {
        $ordered = [];
        $visiting = [];
        $visit = static function (ErasedRows $step) use (&$visit, &$ordered, &$visiting, $steps, $references): void {
            $key = spl_object_id($step);
            if (isset($ordered[$key])) {
                return;
            }
            if (isset($visiting[$key])) {
                throw new \LogicException(\sprintf('The rows of %s are kept by rows that are themselves kept by them: an erasure cannot pick either first.', $step->table));
            }
            $visiting[$key] = true;
            $parent = self::parentAmong($step, $steps);
            if (null !== $parent) {
                $visit($parent);
            }
            foreach ($references as $reference) {
                if ($reference->target !== $step->table || !\in_array($reference->kind, [ErasureReference::KEEP, ErasureReference::ARCHIVE], true)) {
                    continue;
                }
                if (ErasureReference::ARCHIVE === $reference->kind && null === $step->archived) {
                    throw new \LogicException(\sprintf('%s.%s has the rows of %s archived, and the part %s only erases them.', $reference->table, $reference->column, $step->table, $step->part));
                }
                foreach ($steps as $keeper) {
                    // A table's rows naming one another (one merged into another) are settled as they are picked.
                    if ($keeper->table === $reference->table && $keeper->table !== $step->table) {
                        $visit($keeper);
                    }
                }
            }
            unset($visiting[$key]);
            $ordered[$key] = $step;
        };
        foreach ($steps as $step) {
            $visit($step);
        }
        $this->steps = array_values($ordered);
    }

    /**
     * The order rows go back in, and the reverse of the one they are deleted in: a step after the one its rows belong to
     * and after every step on a table its own names by a foreign key, so that no row stands naming one that is not there.
     *
     * @param list<array{table: string, column: string, target: string}> $foreignKeys
     *
     * @return list<int> positions in this plan
     */
    public function written(array $foreignKeys): array
    {
        $written = [];
        $visiting = [];
        $visit = function (int $position) use (&$visit, &$written, &$visiting, $foreignKeys): void {
            if (isset($written[$position])) {
                return;
            }
            $step = $this->steps[$position];
            if (isset($visiting[$position])) {
                throw new \LogicException(\sprintf('The rows of %s name rows that name them back: an erasure cannot put either back first.', $step->table));
            }
            $visiting[$position] = true;
            $parent = $this->parentOf($step);
            if (null !== $parent) {
                $visit($parent);
            }
            foreach ($foreignKeys as ['table' => $table, 'target' => $target]) {
                if ($table === $step->table && $target !== $table) {
                    foreach ($this->stepsOn($target) as $named) {
                        $visit($named);
                    }
                }
            }
            unset($visiting[$position]);
            $written[$position] = $position;
        };
        foreach (array_keys($this->steps) as $position) {
            $visit($position);
        }

        return array_values($written);
    }

    /** @return ?int the position of the step taking the rows this one's belong to */
    public function parentOf(ErasedRows $step): ?int
    {
        $parent = self::parentAmong($step, $this->steps);

        return null === $parent ? null : $this->positionOf($parent);
    }

    /** @return list<int> the positions of the steps erasing this table */
    public function stepsOn(string $table): array
    {
        return array_keys(array_filter($this->steps, static fn (ErasedRows $step): bool => $step->table === $table));
    }

    private function positionOf(ErasedRows $step): int
    {
        $position = array_search($step, $this->steps, true);

        return \is_int($position) ? $position : throw new \LogicException(\sprintf('A step on %s is not in this plan.', $step->table));
    }

    /** @return list<ErasureReference> the references keeping rows of this table */
    public function keeping(string $table): array
    {
        return array_values(array_filter($this->references, static fn (ErasureReference $reference): bool => ErasureReference::KEEP === $reference->kind && $reference->target === $table));
    }

    /** @return list<ErasureReference> the references having rows of this table archived */
    public function archiving(string $table): array
    {
        return array_values(array_filter($this->references, static fn (ErasureReference $reference): bool => ErasureReference::ARCHIVE === $reference->kind && $reference->target === $table));
    }

    /** @return list<ErasureReference> the links this plan cuts: columns of rows that stay, naming rows it takes */
    public function links(): array
    {
        return array_values(array_filter($this->references, fn (ErasureReference $reference): bool => ErasureReference::LINK === $reference->kind && null !== $reference->target && [] !== $this->stepsOn($reference->target)));
    }

    /** @param list<ErasedRows> $steps */
    private static function parentAmong(ErasedRows $step, array $steps): ?ErasedRows
    {
        if (null === $step->parentTable) {
            return null;
        }
        $parents = array_values(array_filter($steps, static fn (ErasedRows $other): bool => $other->part === $step->part && $other->table === $step->parentTable));

        return 1 === \count($parents) ? $parents[0] : throw new \LogicException(\sprintf('The rows of %s belong to rows of %s, which %d steps of the part %s take instead of one.', $step->table, $step->parentTable, \count($parents), $step->part));
    }
}
