<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application\Merge;

use App\Records\Application\Chosen\NoRecordChosen;
use App\Records\Application\Chosen\TooManyRecords;
use App\Records\Application\RecordCatalogue;
use App\Records\Application\RecordStore;
use App\Records\Application\RecordSubject;
use App\Records\Application\RemoveRecords;
use App\Records\Application\UnknownRecords;
use App\Shared\Application\ListLimits;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * What a merge would do to each record, said before anything runs: what moves to the record kept, by table, what
 * stays naming the record merged away, and what its subject's module carries beyond the rows (a product's stock), as
 * its `MergeEffects` says it to this person. Counts only, never what the rows hold.
 */
final readonly class PreviewMerge
{
    public function __construct(
        private RecordCatalogue $catalogue,
        private RecordStore $store,
        private ListLimits $limits,
        /** @var iterable<MergeEffects> */
        #[AutowireIterator('app.record.merge_effects')]
        private iterable $effects = [],
    ) {
    }

    /**
     * @return list<array{id: string, label: string, moves: list<array{table: string, count: int}>, stays: list<array{table: string, count: int}>, carries: list<array{kind: string, params: array<string, string|int>}>}>
     *
     * @throws NoRecordChosen
     * @throws TooManyRecords
     * @throws UnknownRecords
     */
    public function handle(Company $company, RecordSubject $subject, mixed $ids, MergeActor $actor): array
    {
        if (null === $subject->mergedAway) {
            throw new UnknownRecords(\sprintf('A %s is not merged.', $subject->table));
        }
        $chosen = RemoveRecords::chosen($ids, $this->limits);

        $labels = $this->store->labels($company->getId(), $subject, $chosen);
        if (\count($labels) !== \count($chosen)) {
            throw new UnknownRecords(\sprintf('The company has not every %s asked for.', $subject->table));
        }
        $merging = $this->store->merging($company->getId(), $chosen, $this->catalogue->counted($subject->table));
        $carries = [];
        foreach ($this->effects as $effects) {
            if ($effects->subject() === $subject->table) {
                // Several modules may each carry something of one subject: what one says joins what the others said.
                foreach ($effects->previewing($company->getId(), $chosen, $actor) as $id => $said) {
                    $carries[$id] = [...$carries[$id] ?? [], ...$said];
                }
            }
        }
        $preview = [];
        foreach ($chosen as $id) {
            $key = $id->toRfc4122();
            $preview[] = ['id' => $key, 'label' => $labels[$key], 'moves' => $merging[$key]['moves'], 'stays' => $merging[$key]['stays'], 'carries' => $carries[$key] ?? []];
        }

        return $preview;
    }
}
