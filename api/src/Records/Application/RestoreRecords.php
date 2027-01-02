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
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Identity\Application\StepUp\StepUpRequired;
use App\Records\Application\Merge\FollowMerges;
use App\Records\Application\Merge\MergeAlias;
use App\Records\Application\Merge\MergeEffects;
use App\Records\Application\Merge\MergeRefused;
use App\Records\Application\Merge\MergeTransacted;
use App\Records\Domain\Exception\RemovalNoLongerPending;
use App\Records\Domain\Model\RecordRemoval;
use App\Records\Domain\Repository\RecordRemovalRepository;
use App\Records\Domain\ValueObject\RemovalKind;
use App\Shared\Application\Effect;
use App\Shared\Application\Effects;
use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Uid\Uuid;

/**
 * Puts back every record a delete took, as they were, until its window ends; all of them or none, with what the context
 * that made the removal puts back beside them (an import's undo, the stock it took back). A merge is undone the
 * same way, and every row it pointed at the record kept that still names it is pointed back, a value changed there since
 * staying with it, which the answer says; undoing one takes the
 * proof merging took, and is refused once the record kept traded since (goods received, an expense in the books). A
 * delete's or an import's restore asks none, since it only puts back what the person's own action took, unless the
 * operator makes every restore ask one (app.step_up.on_restore). A link the delete emptied is written back where it is
 * still empty, and the answer says how many were not. What names a record merged into another since comes back under
 * the one kept (`FollowMerges`).
 */
final readonly class RestoreRecords implements DeclaresAuditActions
{
    /** The links a delete emptied that its restore did not write back, one table and column each, with how many rows. */
    public const string LINKS_NOT_RESTORED = 'records.links_not_restored';
    /** The rows only placed on the record that its restore did not place again, placed elsewhere since: they stay there. */
    public const string PLACED_NOT_RESTORED = 'records.placed_not_restored';
    /** The values changed on the record kept since a merge, which its undo leaves there, one table each, with how many. */
    public const string MERGE_VALUES_KEPT = 'records.merge_values_kept';

    public function __construct(
        private RecordStore $store,
        private RecordRemovalRepository $removals,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
        private ConfirmStepUp $stepUp,
        private RecordCatalogue $catalogue,
        private LiveChanges $liveChanges,
        private Effects $saying,
        private FollowMerges $merges,
        /** Whether every restore asks a proof given again, as a merge's undo always does: an operator's choice. */
        #[Autowire(param: 'app.step_up.on_restore')]
        private bool $onRestore,
        /** @var iterable<MergeEffects> */
        #[AutowireIterator('app.record.merge_effects')]
        private iterable $effects = [],
        /** @var iterable<RemovalRestored> */
        #[AutowireIterator('app.record.removal_restored')]
        private iterable $restored = [],
    ) {
    }

    /**
     * @throws UnknownRecords
     * @throws RemovalNoLongerPending
     * @throws RemovalConflict
     * @throws StepUpRequired         when it undoes a merge, or the operator asks one of every restore, without a proof given again in the last few minutes
     * @throws MergeAlias             when the record a merge kept was merged into another since
     * @throws MergeTransacted        when the record a merge kept traded since
     * @throws MergeRefused           when a module refuses to undo what it did for the merge
     */
    public function handle(Company $company, Uuid $removalId, ?Uuid $actorUserId): RecordRemoval
    {
        return $this->transactions->run(function () use ($company, $removalId, $actorUserId): RecordRemoval {
            $removal = $this->removals->lockedOfId($company->getId(), $removalId) ?? throw new UnknownRecords('The company has no such delete.');
            $now = $this->clock->now();
            // What it puts back under a record of its kind is read against the tree as it stands.
            if ($this->catalogue->sitsUnderItsOwn($removal->getSubject())) {
                $this->store->holdTree($company->getId(), $removal->getSubject());
            }
            $merge = RemovalKind::Merge === $removal->getKind();
            $naming = $this->catalogue->naming($removal->getSubject());
            $kept = $removal->kept();
            if ($merge && null !== $kept) {
                $merged = $removal->recordIds();
                // Held as the merge held them, before the refusals read them: the documents and what was filed under them that it moved, the records and what
                // the modules hold of them, then the rest it moved. A document sent at the same moment is waited for and
                // counts, never handed back to a record its paper does not name.
                $this->store->lockMovedDocuments($company->getId(), $removal->getId(), $naming);
                foreach ($this->effects as $effects) {
                    if ([] !== $merged && $effects->subject() === $removal->getSubject()) {
                        $effects->holding($company->getId(), Uuid::fromString($kept['id']), $merged);
                    }
                }
                $this->store->lockedLabels($company->getId(), $this->catalogue->subject($removal->getSubject()), [Uuid::fromString($kept['id']), ...$removal->recordIds()]);
                $this->store->lockMoved($company->getId(), $removal->getId());
            }
            $this->refuse($company, $removal, $actorUserId);
            if ($merge && null !== $kept) {
                $this->merges->replayWithout($company->getId(), $removal->getId(), $removal->getSubject());
                // What the merge moved and was deleted since is the merged record's again, in the bin or, when it went
                // with the record kept, among what is put back here.
                $this->store->takeCopiesBack($company->getId(), $removal->getId(), $removal->getSubject(), Uuid::fromString($kept['id']), $naming);
                foreach ($this->effects as $effects) {
                    if ($effects->subject() === $removal->getSubject()) {
                        $effects->beforeUnmerging($company->getId(), $removal->getId(), Uuid::fromString($kept['id']));
                    }
                }
            }
            $this->merges->handle($company->getId(), $removal->getId(), $removal->recordIds());
            $parting = $merge ? $this->merges->parting($company->getId(), $removal->getId()) : [];
            // The rows first: a refused restore leaves the removal as it was, in memory too. What a merge moved goes back
            // once the records it names stand again.
            $left = $this->store->restore($company->getId(), $removal->getId());
            if ($merge) {
                foreach ($this->store->moveBack($company->getId(), $removal->getId(), $naming) as $changed) {
                    $this->saying->said(new Effect(self::MERGE_VALUES_KEPT, $removal->getId(), $changed));
                }
                $this->merges->standApart($company->getId(), $parting);
                $merged = $removal->recordIds();
                if (null !== $kept && [] !== $merged) {
                    foreach ($this->effects as $effects) {
                        if ($effects->subject() === $removal->getSubject()) {
                            $effects->unmerging($company->getId(), $removal->getId(), Uuid::fromString($kept['id']), $merged, $actorUserId, $now);
                        }
                    }
                }
            }
            foreach ($this->restored as $restored) {
                $restored->restored($company, $removal, $actorUserId);
            }
            // What a delete noted beyond its records has been read back by now; a merge's notes went with its rows.
            if (!$merge) {
                $this->store->forgetChanges($company->getId(), $removal->getId());
            }
            $removal->restore($now);
            $this->removals->save($removal);
            foreach ($removal->recordIds() as $id) {
                $this->audit->record(new AuditEntry($removal->getSubject(), $id, $removal->getSubject().($merge ? '.merge_undone' : '.restored'), $actorUserId, [], $company->getId()));
            }
            $placed = \array_map(static fn (RecordReference $reference): string => $reference->table.'.'.$reference->column, array_filter($naming, static fn (RecordReference $reference): bool => RecordUse::Placed === $reference->onDelete));
            foreach ($left as $links) {
                if (\in_array($links['table'].'.'.$links['column'], $placed, true)) {
                    $this->saying->said(new Effect(self::PLACED_NOT_RESTORED, $removal->getId(), $links));
                } else {
                    $this->saying->said(new Effect(self::LINKS_NOT_RESTORED, $removal->getId(), $links));
                }
            }
            // A link the delete emptied, written back or not, changed rows of another table that no audit entry names.
            $emptied = [...array_filter($naming, static fn (RecordReference $reference): bool => \in_array($reference->onDelete, [RecordUse::Cleared, RecordUse::Placed], true)), ...$this->catalogue->ofAliases($removal->getSubject())];
            foreach (array_unique(\array_map(static fn (RecordReference $reference): string => $reference->table, array_filter($emptied, static fn (RecordReference $reference): bool => $reference->table !== $removal->getSubject()))) as $table) {
                $this->liveChanges->stage(new LiveChange($table, null, $removal->getSubject().'.restored', $actorUserId, $company->getId()));
            }
            if ($merge) {
                foreach (array_unique(\array_map(static fn (RecordReference $reference): string => $reference->table, array_filter($naming, static fn (RecordReference $reference): bool => \in_array($reference->onMerge, [RecordMerge::Moves, RecordMerge::MovesOrDrops], true)))) as $table) {
                    if ($table !== $removal->getSubject()) {
                        $this->liveChanges->stage(new LiveChange($table, null, $removal->getSubject().'.merge_undone', $actorUserId, $company->getId()));
                    }
                }
            }

            return $removal;
        });
    }

    /**
     * What refuses this restore before anything is put back, read only: said at once to the person asking, before the
     * restore is queued for a worker, which asks again under the removal's lock when it runs.
     *
     * @throws UnknownRecords
     * @throws RemovalNoLongerPending
     * @throws StepUpRequired
     * @throws RemovalConflict        when a record a merge kept or took is gone, erased since
     * @throws MergeAlias
     * @throws MergeTransacted
     */
    public function refusing(Company $company, Uuid $removalId, ?Uuid $actorUserId): RecordRemoval
    {
        $removal = $this->removals->ofId($company->getId(), $removalId) ?? throw new UnknownRecords('The company has no such delete.');
        $this->refuse($company, $removal, $actorUserId);

        return $removal;
    }

    /**
     * @throws RemovalNoLongerPending
     * @throws StepUpRequired
     * @throws RemovalConflict        when a record a merge kept or took is gone, erased since
     * @throws MergeAlias
     * @throws MergeTransacted
     */
    private function refuse(Company $company, RecordRemoval $removal, ?Uuid $actorUserId): void
    {
        if (!$removal->isRestorableAt($this->clock->now())) {
            throw $removal->noLongerPending();
        }
        $merge = RemovalKind::Merge === $removal->getKind();
        $kept = $removal->kept();
        if ($merge && null !== $kept) {
            // Merged into another since, the record kept holds what this merge gave it under that one: that merge is
            // undone first, or this one would hand back what is no longer the record kept's.
            $subject = $this->catalogue->subject($removal->getSubject());
            // The records merged into it stand as its aliases: one of them gone was erased, and comes back with that
            // erasure alone. Handing back the others would leave it an alias no merge explains.
            $merged = [Uuid::fromString($kept['id']), ...$removal->recordIds()];
            if (MergedAway::Aliased === $subject->mergedAway && \count($this->store->labels($company->getId(), $subject, $merged)) !== \count($merged)) {
                throw new RemovalConflict($removal->getSubject());
            }
            if ([] !== $this->store->mergedAwayAmong($company->getId(), $subject, [Uuid::fromString($kept['id'])])) {
                throw new MergeAlias(\sprintf('The %s this merge kept was merged into another since: that merge is undone first.', $removal->getSubject()));
            }
            $traded = $this->store->tradedSince($company->getId(), Uuid::fromString($kept['id']), $this->catalogue->naming($removal->getSubject()), $removal->getRemovedAt());
            if ([] !== $traded) {
                throw new MergeTransacted($traded);
            }
        }
        // Asked once every refusal above is said: nobody proves who they are only to be told no.
        if (($merge || $this->onRestore) && (null === $actorUserId || !$this->stepUp->isRecent($actorUserId))) {
            throw new StepUpRequired($merge ? 'Undoing a merge takes a proof given again in the last few minutes.' : 'This installation asks a proof given again in the last few minutes to restore.');
        }
    }

    /** Each record put back, and each merge undone for a subject that merges. */
    public function auditActions(): array
    {
        $actions = [];
        foreach ($this->catalogue->subjects() as $subject) {
            $actions[$subject->table.'.restored'] = new Recorded($subject->table, AuditScope::Company);
            if (null !== $subject->mergedAway) {
                $actions[$subject->table.'.merge_undone'] = new Recorded($subject->table, AuditScope::Company);
            }
        }

        return $actions;
    }
}
