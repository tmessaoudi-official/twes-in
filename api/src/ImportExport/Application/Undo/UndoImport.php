<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Undo;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Identity\Application\StepUp\StepUpRequired;
use App\ImportExport\Application\ImportCatalogue;
use App\ImportExport\Application\ImportSettings;
use App\ImportExport\Application\RunImport;
use App\ImportExport\Domain\Model\ImportRun;
use App\ImportExport\Domain\Repository\ImportRunRepository;
use App\Records\Application\RecordCatalogue;
use App\Records\Application\RemoveRecords;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Uid\Uuid;

/**
 * « Annuler cet import », within the company's undo window: what the file created and nothing used since goes to
 * « Récemment supprimés », as one delete the bin puts back whole; what something uses stays, and is said; the stock it
 * brought is taken back by movements of its own. What it changed is written back as it was (PutBackImportChanges), but
 * where someone changed it since; a run kept before its changes were (none of them noted) leaves what it changed as it
 * stands. It takes the proof given again a few minutes ago, as the import of what is sensitive does, and runs once.
 *
 * The caller has checked the person may write the import's subject, in a company whose module is on.
 */
final readonly class UndoImport implements DeclaresAuditActions
{
    /**
     * @param iterable<UndoesImportedRows>     $rows
     * @param iterable<PutsBackImportRemovals> $putsBack
     */
    public function __construct(
        private ImportRunRepository $runs,
        private RecordCatalogue $records,
        private ImportCatalogue $imports,
        private PutBackImportChanges $changes,
        private RemoveRecords $remove,
        private ImportedStock $stock,
        private ConfirmStepUp $stepUp,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
        private ReadSetting $settings,
        #[Autowire(param: 'app.records.undoable_for')]
        private string $undoableFor,
        #[AutowireIterator('app.import.undoes_rows')]
        private iterable $rows,
        #[AutowireIterator('app.import.puts_back_removals')]
        private iterable $putsBack = [],
    ) {
    }

    /**
     * @throws StepUpRequired    without a proof given again in the last few minutes
     * @throws UnknownImportRun  when the company has no such import
     * @throws ImportNotUndoable when it was taken back already, or its window is over, or (where the company says so) stock
     *                           others stand on since keeps part of it
     */
    public function handle(Company $company, Uuid $runId, ?Uuid $actorUserId): ImportUndone
    {
        $this->refusing($company, $runId, $actorUserId);

        return $this->transactions->run(function () use ($company, $runId, $actorUserId): ImportUndone {
            // Again under the lock: another tab may have taken it back while the proof was given.
            $run = $this->refuseWhatCannotGo($this->runs->lockedOfId($company->getId(), $runId));
            $now = $this->clock->now();

            $this->stock->hold($company, $runId);
            // Before anything goes: a record the file changed may have been pointed at one it created, which is then in use.
            $import = $this->imports->declaration($run->getSubject());
            $changes = $this->changes->putBack($company, $import, $this->runs->changedBy($company->getId(), $runId), $actorUserId);
            $created = $this->runs->createdBy($company->getId(), $runId);
            $subjects = $this->records->subjects();
            $removedRows = $this->runs->removedBy($company->getId(), $runId);
            [$rowsKept, $removedRows] = $this->broughtBack($company, $removedRows, true, $actorUserId);
            // The rows no person deletes first: a link to a vendor goes before the product it links could.
            foreach ($this->rows as $handler) {
                $mine = array_intersect_key($created, array_flip($handler->tables()));
                if ([] !== $mine) {
                    array_push($rowsKept, ...$handler->undo($company, $mine, $actorUserId));
                }
                $created = array_diff_key($created, $mine);
            }
            $removal = null;
            $removed = $kept = [];
            foreach ($created as $table => $ids) {
                $subject = $subjects[$table] ?? throw new \LogicException(\sprintf('An import created rows of %s, which nothing takes back.', $table));
                $taken = $this->remove->removeImported($company, $subject, $ids, $runId, $actorUserId);
                if (null !== $taken->removal) {
                    if (null !== $removal) {
                        throw new \LogicException('An import creates the records of its one subject, which go to the bin as one delete.');
                    }
                    $removal = $taken->removal;
                }
                array_push($removed, ...$taken->removed);
                array_push($kept, ...$taken->kept);
            }
            // What a file replacing a list dropped comes back once what it added is gone, through its module's own rules.
            [$after, $removedRows] = $this->broughtBack($company, $removedRows, false, $actorUserId);
            array_push($rowsKept, ...$after);
            if ([] !== $removedRows) {
                throw new \LogicException(\sprintf('An import removed rows of %s, which nothing puts back.', implode(', ', array_keys($removedRows))));
            }
            $changes = $this->changes->tryAgain($company, $import, $changes, $actorUserId);
            // The stock last: the records gone took their own movements with them, whatever is left is taken back.
            $undoId = Uuid::v7();
            $stock = $this->stock->takeBack($company, $runId, $undoId, $actorUserId);
            // Refused whole where the company says so: thrown inside the transaction, nothing above stays taken back.
            if ([] !== $stock['kept'] && ImportSettings::UNDO_REFUSE === $this->settings->value(new SettingContext($company), ImportSettings::UNDO_STOCK_CONFLICT)) {
                throw new ImportNotUndoable(ImportNotUndoable::STOCK_STANDS, 'Stock others stand on since keeps this import from being taken back whole.', $stock['kept']);
            }

            $run->undo($undoId, $actorUserId, $now, $removal?->getId());
            $this->runs->save($run);
            $this->audit->record(new AuditEntry(RunImport::RUN_KIND, $runId, 'import.undone', $actorUserId, [], $company->getId()));

            return new ImportUndone($removal?->getId(), $removed, $kept, $rowsKept, $stock['takenBack'], $stock['kept'], $stock['costsKept'], $run->getUpdated(), array_values(array_reverse($changes->records)), array_values($changes->kept), array_values($changes->noted));
        });
    }

    /**
     * What the file removed put back by the modules that do it before, or after, what it added goes.
     *
     * @param array<string, list<array{id: Uuid, what: array<string, mixed>}>> $removed
     *
     * @return array{list<array{label: string, reason: string}>, array<string, list<array{id: Uuid, what: array<string, mixed>}>>} what could not come back, and what is left to put back
     */
    private function broughtBack(Company $company, array $removed, bool $before, ?Uuid $actorUserId): array
    {
        $kept = [];
        foreach ($this->putsBack as $handler) {
            $mine = $before === $handler->beforeWhatWasAddedGoes() ? array_intersect_key($removed, array_flip($handler->tables())) : [];
            if ([] !== $mine) {
                array_push($kept, ...$handler->putBack($company, $mine, $actorUserId));
            }
            $removed = array_diff_key($removed, $mine);
        }

        return [$kept, $removed];
    }

    /**
     * What refuses this undo before anything is taken back, read only: said at once to the person asking, before the
     * undo is queued for the worker, which asks again when it runs.
     *
     * @throws StepUpRequired    without a proof given again in the last few minutes
     * @throws UnknownImportRun  when the company has no such import
     * @throws ImportNotUndoable when it was taken back already, or its window is over
     */
    public function refusing(Company $company, Uuid $runId, ?Uuid $actorUserId): ImportRun
    {
        // Refused before a proof is asked: one given for an import that cannot be taken back would be asked for nothing.
        // Stock others stand on is known only by taking it back, so that refusal comes after the proof.
        $run = $this->refuseWhatCannotGo($this->runs->ofId($company->getId(), $runId));
        if (null === $actorUserId || !$this->stepUp->isRecent($actorUserId)) {
            throw new StepUpRequired('Undoing an import takes a proof given again in the last few minutes.');
        }

        return $run;
    }

    private function refuseWhatCannotGo(?ImportRun $run): ImportRun
    {
        if (null === $run) {
            throw new UnknownImportRun('The company has no such import.');
        }
        if (null !== $run->getUndoneAt()) {
            throw new ImportNotUndoable(ImportNotUndoable::UNDONE, 'This import was taken back already.');
        }
        if (!$run->isUndoableAt($this->clock->now(), new \DateInterval($this->undoableFor))) {
            throw new ImportNotUndoable(ImportNotUndoable::FINAL, 'This import can no longer be taken back: the time to do so is over.');
        }

        return $run;
    }

    public function auditActions(): array
    {
        return [
            'import.undone' => new Recorded(RunImport::RUN_KIND, AuditScope::Company),
        ];
    }
}
