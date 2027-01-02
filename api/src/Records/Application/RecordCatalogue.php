<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** Every subject and every reference the modules declared, each column said once per subject. */
final readonly class RecordCatalogue
{
    /** The column of an alias naming the record it was merged into, which is what it stands for. */
    private const string ALIAS_LINK = 'merged_into_id';

    /** @var array<string, RecordSubject> by table */
    private array $subjects;

    /** @var list<RecordReference> */
    private array $references;

    /** @var list<DeclaresRecordReferences> */
    private array $declarations;

    /** @param iterable<DeclaresRecordReferences> $declarations */
    public function __construct(#[AutowireIterator('app.record.references')] iterable $declarations)
    {
        $this->declarations = array_values([...$declarations]);
        $subjects = [];
        $references = [];
        foreach ($this->declarations as $declaration) {
            foreach ($declaration->subjects() as $subject) {
                if (isset($subjects[$subject->table])) {
                    throw new \LogicException(\sprintf('%s declares the subject %s, which another module already declared.', $declaration::class, $subject->table));
                }
                $subjects[$subject->table] = $subject;
            }
            $references = [...$references, ...$declaration->references()];
        }

        $said = [];
        foreach ($references as $reference) {
            if (null !== $reference->subject && !isset($subjects[$reference->subject])) {
                throw new \LogicException(\sprintf('%s.%s names %s, which no module declares a subject.', $reference->table, $reference->column, $reference->subject));
            }
            $key = "$reference->table.$reference->column>".($reference->subject ?? '*');
            if (isset($said[$key])) {
                throw new \LogicException(\sprintf('%s is declared twice.', $key));
            }
            $said[$key] = true;
            if (RecordMerge::MovesOrDrops === $reference->onMerge && [] === $reference->twinColumns) {
                throw new \LogicException(\sprintf('%s.%s drops its twins in a merge and says no column that makes one.', $reference->table, $reference->column));
            }
            if (null !== $reference->subject && RecordMerge::Stays === $reference->onMerge && MergedAway::Removed === $subjects[$reference->subject]->mergedAway) {
                throw new \LogicException(\sprintf('%s is removed by a merge, and %s.%s keeps naming the record merged away.', $reference->subject, $reference->table, $reference->column));
            }
        }

        $this->subjects = $subjects;
        $this->references = $references;
    }

    /** @return list<DeclaresRecordReferences> */
    public function declarations(): array
    {
        return $this->declarations;
    }

    /** @return array<string, RecordSubject> by table */
    public function subjects(): array
    {
        return $this->subjects;
    }

    /** @return list<RecordReference> */
    public function references(): array
    {
        return $this->references;
    }

    /** @throws UnknownRecords when no module declares the subject */
    public function subject(string $table): RecordSubject
    {
        return $this->subjects[$table] ?? throw new UnknownRecords(\sprintf('No module declares %s as a subject.', $table));
    }

    /**
     * The references naming one subject's records, those said of every subject left out.
     *
     * @return list<RecordReference>
     */
    public function naming(string $subject): array
    {
        return array_values(array_filter($this->references, static fn (RecordReference $reference): bool => $subject === $reference->subject));
    }

    /** Whether a subject's records sit under one another, which a merge or a restore changes only with their tree held. */
    public function sitsUnderItsOwn(string $subject): bool
    {
        return array_any($this->naming($subject), static fn (RecordReference $reference): bool => $reference->isTreeLink());
    }

    /**
     * What names one subject's records as a person sees it, for a use or a count: a record merged away into another names
     * nothing by its own columns, but as the alias of what it was merged into.
     *
     * @return list<RecordReference>
     */
    public function counted(string $subject): array
    {
        return \array_map(fn (RecordReference $reference): RecordReference => $this->heldByAliases($reference) ? $reference->leavingAliasesOut() : $reference, $this->naming($subject));
    }

    /**
     * The links the records merged away hold to one subject's records, which their foreign keys keep though nobody sees
     * them: a delete empties them, and its restore writes them back.
     *
     * @return list<RecordReference>
     */
    public function ofAliases(string $subject): array
    {
        return \array_map(static fn (RecordReference $reference): RecordReference => $reference->ofAliasesAlone(), array_values(array_filter($this->naming($subject), $this->heldByAliases(...))));
    }

    private function heldByAliases(RecordReference $reference): bool
    {
        return self::ALIAS_LINK !== $reference->column
            && MergedAway::Aliased === ($this->subjects[$reference->table] ?? null)?->mergedAway
            && RecordUse::Ignored !== $reference->onDelete;
    }
}
