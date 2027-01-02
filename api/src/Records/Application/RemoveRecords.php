<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Records\Application\Chosen\NoRecordChosen;
use App\Records\Application\Chosen\TooManyRecords;
use App\Records\Application\Links\ConfigurationLinks;
use App\Records\Application\Merge\MergeAlias;
use App\Records\Domain\Model\RecordRemoval;
use App\Records\Domain\Repository\RecordRemovalRepository;
use App\Shared\Application\Effect;
use App\Shared\Application\Effects;
use App\Shared\Application\ListLimits;
use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Uid\Uuid;

/**
 * Deletes records nothing names, with the rows that belong to them, all of them or none: one a row still names, through a foreign key or not, refuses the
 * whole delete and says what names it, before anything is deleted, so that no foreign key emptying its column on delete
 * lets it through. The records are locked first, so nothing comes to name one between the count and the delete, except
 * a row naming it with no foreign key, written meanwhile by another request that never reads the record itself.
 *
 * A link that only sets something up (declared `cleared`: a subcategory's category, a vendor's default expense
 * category) refuses the delete as a use does, unless the company has its deletes empty those (ConfigurationLinks): the
 * delete then empties each, copied for the restore to write back, and says how many in its answer.
 */
final readonly class RemoveRecords implements DeclaresAuditActions
{
    /** The links a delete emptied, one table and column each, with how many rows. */
    public const string LINKS_CLEARED = 'records.links_cleared';

    public function __construct(
        private RecordCatalogue $catalogue,
        private RecordStore $store,
        private RecordRemovalRepository $removals,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
        private RecordsUndoWindow $windows,
        private RecordUses $uses,
        private ConfigurationLinks $links,
        private Effects $effects,
        private LiveChanges $liveChanges,
        private ListLimits $limits,
        /** @var iterable<RemovalEffects> */
        #[AutowireIterator('app.record.removal_effects')]
        private iterable $removing = [],
    ) {
    }

    /**
     * @throws NoRecordChosen
     * @throws TooManyRecords
     * @throws UnknownRecords
     * @throws MergeAlias
     * @throws RecordsInUse
     */
    public function handle(Company $company, RecordSubject $subject, mixed $ids, ?Uuid $actorUserId): RecordRemoval
    {
        $chosen = self::chosen($ids, $this->limits);

        return $this->transactions->run(function () use ($company, $subject, $chosen, $actorUserId): RecordRemoval {
            $clearing = $this->links->cleared($company);
            $naming = $this->catalogue->counted($subject->table);
            if ($clearing) {
                // What a save holds before it names a record, a delete emptying that link holds first too, as a merge does.
                $this->store->lockDocumentsToMove($company->getId(), $chosen, self::of($naming, RecordUse::Cleared));
            }
            $labels = $this->store->lockedLabels($company->getId(), $subject, $chosen);
            if (\count($labels) !== \count($chosen)) {
                throw new UnknownRecords(\sprintf('The company has not every %s asked for.', $subject->table));
            }
            // An alias stands for what the books and the stock still name: it goes only with the merge's undo.
            if (MergedAway::Aliased === $subject->mergedAway && [] !== $this->store->mergedAwayAmong($company->getId(), $subject, $chosen)) {
                throw new MergeAlias(\sprintf('A %s merged into another is not deleted.', $subject->table));
            }
            $used = $this->uses->of($company, $subject->table, $chosen);
            if ([] !== $used) {
                $records = [];
                foreach ($chosen as $id) {
                    $uses = $used[$id->toRfc4122()] ?? null;
                    if (null !== $uses) {
                        $records[] = ['id' => $id->toRfc4122(), 'label' => $labels[$id->toRfc4122()], 'uses' => $uses];
                    }
                }
                \assert([] !== $records);

                throw new RecordsInUse($records);
            }

            $items = \array_map(static fn (Uuid $id): array => ['id' => $id->toRfc4122(), 'label' => $labels[$id->toRfc4122()]], $chosen);
            // The record first: every row copied names it.
            $now = $this->clock->now();
            $removal = new RecordRemoval(Uuid::v7(), $company, $subject->table, $items, $actorUserId, $now, $this->windows->keptFrom($company, $now));
            $this->removals->save($removal);
            // What the delete changes beyond the records, while they stand: copied after it, they keep what it changed.
            foreach ($this->removing as $effects) {
                if ($effects->subject() === $subject->table) {
                    $effects->removing($company->getId(), $removal->getId(), $chosen);
                }
            }
            // The links first: their foreign keys hold the records until they are emptied. Used, they refused the delete above.
            $emptied = $clearing ? $this->store->clear($company->getId(), $removal->getId(), $chosen, self::of($naming, RecordUse::Cleared)) : [];
            // A row only placed on the record is taken off it whatever the company chose, and put back with it: nothing to say.
            $unplaced = $this->store->clear($company->getId(), $removal->getId(), $chosen, self::of($naming, RecordUse::Placed));
            // Nor is the link of a record merged away anything to say: it is shown nowhere.
            $this->store->clear($company->getId(), $removal->getId(), $chosen, $this->catalogue->ofAliases($subject->table));
            $this->store->remove($company->getId(), $removal->getId(), $subject, $chosen, self::of($naming, RecordUse::Owned));
            foreach ($chosen as $id) {
                $this->audit->record(new AuditEntry($subject->table, $id, $subject->table.'.deleted', $actorUserId, [], $company->getId()));
            }
            foreach ($unplaced as $links) {
                $this->liveChanges->stage(new LiveChange($links['table'], null, $subject->table.'.deleted', $actorUserId, $company->getId()));
            }
            foreach ($emptied as $links) {
                $this->effects->said(new Effect(self::LINKS_CLEARED, $removal->getId(), $links));
                // The records' own table is heard through their audit entries; another's rows changed without one.
                if ($links['table'] !== $subject->table) {
                    $this->liveChanges->stage(new LiveChange($links['table'], null, $subject->table.'.deleted', $actorUserId, $company->getId()));
                }
            }

            return $removal;
        });
    }

    /**
     * Takes back the records of one subject an import created, all those nothing uses and none of the others: the rows
     * that import wrote naming one (the goods it brought) belong to it for this, and go with it. What a record kept names
     * is kept too, a category under which a kept one sits. One deleted or merged away since stays as it is. Runs inside the undo's transaction, which locks the records first.
     *
     * @param list<Uuid> $ids
     */
    public function removeImported(Company $company, RecordSubject $subject, array $ids, Uuid $runId, ?Uuid $actorUserId): ImportedRecordsTaken
    {
        return $this->transactions->run(function () use ($company, $subject, $ids, $runId, $actorUserId): ImportedRecordsTaken {
            $labels = [] === $ids ? [] : $this->store->lockedLabels($company->getId(), $subject, $ids);
            $present = array_values(array_filter($ids, static fn (Uuid $id): bool => isset($labels[$id->toRfc4122()])));
            if ([] === $present) {
                return new ImportedRecordsTaken(null, [], []);
            }
            $naming = $this->catalogue->counted($subject->table);
            // An import's undo takes only what nothing names: a link that only sets something up keeps the record too,
            // whatever the company's deletes do with those.
            $usedBy = [...self::of($naming, RecordUse::Uses), ...self::of($naming, RecordUse::Cleared)];
            $byImport = \array_map(static fn (RecordReference $reference): RecordReference => $reference->rowsOfImport($runId->toRfc4122()), array_values(array_filter($naming, static fn (RecordReference $reference): bool => null !== $reference->importRunColumn)));
            // A record kept names others as any row does: what it names is kept too, until nothing more is. The rows among
            // those still going are left out of each count, since they go with them.
            $using = [];
            $going = $present;
            do {
                $used = $this->store->uses($company->getId(), $going, $usedBy);
                $own = [] === $byImport ? [] : $this->store->uses($company->getId(), $going, $byImport);
                $merged = MergedAway::Aliased === $subject->mergedAway ? $this->store->mergedAwayAmong($company->getId(), $subject, $going) : [];
                $found = [];
                foreach ($going as $id) {
                    $key = $id->toRfc4122();
                    $uses = self::lessOwn($used[$key] ?? [], $own[$key] ?? []);
                    // An alias stands for what the books and the stock still name: it goes only with the merge's undo.
                    if (\in_array($key, $merged, true)) {
                        $uses[] = ['table' => $subject->table, 'column' => 'merged_into_id', 'count' => 1];
                    }
                    if ([] !== $uses) {
                        $found[$key] = $uses;
                    }
                }
                $using += $found;
                $going = array_values(array_filter($going, static fn (Uuid $id): bool => !isset($found[$id->toRfc4122()])));
            } while ([] !== $found && [] !== $going);

            $removable = $removed = $kept = [];
            foreach ($present as $id) {
                $key = $id->toRfc4122();
                if (isset($using[$key])) {
                    $kept[] = ['id' => $key, 'label' => $labels[$key], 'uses' => $using[$key]];
                    continue;
                }
                $removable[] = $id;
                $removed[] = ['id' => $key, 'label' => $labels[$key]];
            }
            if ([] === $removed) {
                return new ImportedRecordsTaken(null, [], $kept);
            }

            $now = $this->clock->now();
            $removal = RecordRemoval::import(Uuid::v7(), $company, $subject->table, $removed, $actorUserId, $now, $this->windows->keptFrom($company, $now));
            $this->removals->save($removal);
            $this->store->clear($company->getId(), $removal->getId(), $removable, $this->catalogue->ofAliases($subject->table));
            $this->store->remove($company->getId(), $removal->getId(), $subject, $removable, [...self::of($naming, RecordUse::Owned), ...$byImport]);
            foreach ($removable as $id) {
                $this->audit->record(new AuditEntry($subject->table, $id, $subject->table.'.deleted', $actorUserId, [], $company->getId()));
            }

            return new ImportedRecordsTaken($removal, $removed, $kept);
        });
    }

    /**
     * What names a record once the rows its own import wrote are left out.
     *
     * @param list<array{table: string, column: string, count: int}> $uses
     * @param list<array{table: string, column: string, count: int}> $own
     *
     * @return list<array{table: string, column: string, count: int}>
     */
    private static function lessOwn(array $uses, array $own): array
    {
        $left = [];
        foreach ($uses as $use) {
            foreach ($own as $mine) {
                if ($mine['table'] === $use['table'] && $mine['column'] === $use['column']) {
                    $use['count'] -= $mine['count'];
                }
            }
            if ($use['count'] > 0) {
                $left[] = $use;
            }
        }

        return $left;
    }

    /**
     * @param list<RecordReference> $references
     *
     * @return list<RecordReference>
     */
    private static function of(array $references, RecordUse $use): array
    {
        return array_values(array_filter($references, static fn (RecordReference $reference): bool => $use === $reference->onDelete));
    }

    /**
     * The records a request names, each once, read the same way by a delete and a merge.
     *
     * @return non-empty-list<Uuid>
     *
     * @throws NoRecordChosen
     * @throws TooManyRecords
     * @throws UnknownRecords
     */
    public static function chosen(mixed $ids, ListLimits $limits): array
    {
        if (!\is_array($ids) || [] === $ids || !array_is_list($ids)) {
            throw new NoRecordChosen('Choose at least one record to delete.');
        }
        $most = $limits->most(ListLimits::SELECTION);
        if (\count($ids) > $most) {
            throw new TooManyRecords($most);
        }
        $chosen = [];
        foreach ($ids as $id) {
            if (!\is_string($id) || !Uuid::isValid($id)) {
                throw new UnknownRecords('A record is named by its id.');
            }
            $chosen[Uuid::fromString($id)->toRfc4122()] = Uuid::fromString($id);
        }

        return array_values($chosen);
    }

    /** Each record's delete, by the table its subject names. */
    public function auditActions(): array
    {
        $actions = [];
        foreach ($this->catalogue->subjects() as $subject) {
            $actions[$subject->table.'.deleted'] = new Recorded($subject->table, AuditScope::Company);
        }

        return $actions;
    }
}
