<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Messenger;

use App\Identity\Application\StepUp\StepUpRequired;
use App\Identity\Infrastructure\StepUp\ProofsCarried;
use App\ImportExport\Application\ImportCatalogue;
use App\ImportExport\Application\RunImport;
use App\ImportExport\Application\Undo\ImportNotUndoable;
use App\ImportExport\Application\Undo\UndoImport;
use App\ImportExport\Application\Undo\UnknownImportRun;
use App\ImportExport\Application\UnknownImportSubject;
use App\ImportExport\Application\UnreadableImport;
use App\ImportExport\Domain\Model\ImportJob;
use App\ImportExport\Domain\Repository\ImportJobRepository;
use App\ImportExport\Domain\ValueObject\ImportJobKind;
use App\ImportExport\Domain\ValueObject\ImportJobStatus;
use App\ImportExport\Infrastructure\Http\ImportAnswers;
use App\ImportExport\Infrastructure\Http\ImportOrder;
use App\Records\Application\RemovalConflict;
use App\Records\Application\RestoreRecords;
use App\Records\Application\UnknownRecords;
use App\Records\Domain\Exception\RemovalNoLongerPending;
use App\Records\Infrastructure\Http\RemovalAnswers;
use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use App\Shared\Application\Spreadsheet\SpreadsheetReader;
use App\Shared\Application\Spreadsheet\UnreadableSpreadsheet;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Effects\EffectsAnswer;
use App\Shared\Infrastructure\Effects\StagedEffects;
use App\Shared\Infrastructure\Storage\ScratchFiles;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Infrastructure\Worker\ActingForCompany;
use App\Tenancy\Infrastructure\Worker\NoLongerActing;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * Runs a job for its company and as the person who sent it, judged again now (they may have left, or their role
 * changed, or the company switched the subject's module off): a file sent to be imported or previewed, an import's
 * undo, or the restore of what an undo took, each as its request would run it. What the work said beyond its subject
 * (`Effects`), which no answer carries from a worker, is kept on the job for the screen waiting on it.
 *
 * A file's run: The import is the one a request runs, unchanged: one unit of work per file,
 * a preview and a file with any rejected row rolled back whole. The job's end is stored inside that unit, so an import
 * kept is never kept twice: a message handed out again finds its job ended.
 *
 * A job is marked running, committed, before its run: one found running when its message comes again is a job whose
 * worker stopped holding it (killed, its machine switched off), ended as such rather than run again, since a file that
 * stops its worker would otherwise come back for ever. Anything the run did not expect ends it as failed, so a person
 * never waits on a job nothing runs any more.
 */
#[AsMessageHandler]
final readonly class RunImportJob
{
    /** A job whose worker stopped while running it. */
    public const string WORKER_STOPPED = 'worker_stopped';
    /** A job whose run broke on something it did not expect; the log says what. */
    public const string FAILED = 'failed';
    public const string STEP_UP_REQUIRED = 'step_up_required';
    /** The subject's module switched off, or the import or delete gone, since the job was sent. */
    public const string NOT_FOUND = 'not_found';
    /** Records written since in the way of a restore; the report names their table. */
    public const string RESTORE_CONFLICT = 'restore_conflict';
    /** The live change a job's end is said as, to whoever sent it: the screen waiting on it reads it again. */
    public const string KIND = 'import_job';
    public const string ENDED = 'import_job.ended';

    public function __construct(
        private ImportJobRepository $jobs,
        private ImportCatalogue $catalogue,
        private RunImport $import,
        private SpreadsheetReader $reader,
        private ActingForCompany $acting,
        private ProofsCarried $proofs,
        private Transactions $transactions,
        private EntityManagerInterface $entityManager,
        private ScratchFiles $scratch,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private LiveChanges $liveChanges,
        private UndoImport $undo,
        private RestoreRecords $restore,
        private StagedEffects $effects,
        #[Autowire(service: 'doctrine')] private ManagerRegistry $registry,
    ) {
    }

    public function __invoke(ImportToRun $message): void
    {
        $job = $this->jobs->ofId($message->jobId);
        // Forgotten, its company gone, or ended by an earlier delivery of the same message.
        if (null === $job || $job->getStatus()->ended()) {
            return;
        }
        if (!$this->jobs->claim($job->getId())) {
            $this->ended($job->getId(), $job->getAccountId(), ImportJobStatus::Failed, self::WORKER_STOPPED, null, null);

            return;
        }

        try {
            $this->run($job);
        } catch (NoLongerActing $refused) {
            $this->ended($job->getId(), $job->getAccountId(), ImportJobStatus::Refused, $refused->reason, null, null);
        } catch (\Throwable $failure) {
            $this->logger->error('The import job {job} failed: {message}', ['job' => $job->getId()->toRfc4122(), 'message' => $failure->getMessage(), 'exception' => $failure]);
            // A flush that failed closed the entity manager, through which the end is written: it is opened again,
            // in place, so every service holding it writes through the new one. One refused before writing leaves it
            // open with the failed work still in it, which the end's flush would try again: that work is let go.
            if (!$this->entityManager->isOpen()) {
                $this->registry->resetManager();
            } else {
                $this->entityManager->clear();
            }
            $this->ended($job->getId(), $job->getAccountId(), ImportJobStatus::Failed, self::FAILED, null, null);
        }
    }

    /** @throws NoLongerActing */
    private function run(ImportJob $job): void
    {
        $id = $job->getId();
        $subject = $job->getSubject();
        $declaration = $this->catalogue->declaration($subject);
        $proved = $job->isStepUpProved();
        $accountId = $job->getAccountId();
        $kind = $job->getKind();
        $target = $job->getTargetId();
        $options = $job->getOptions();
        $contentHash = $job->getContentHash();

        $this->acting->run($job->getCompany()->getId(), $accountId, $declaration->permission(), function (Company $company) use ($id, $subject, $declaration, $proved, $accountId, $kind, $target, $options, $contentHash): void {
            try {
                $imported = $this->catalogue->subject($subject, $company);
            } catch (UnknownImportSubject) {
                $this->ended($id, $accountId, ImportJobStatus::Refused, self::NOT_FOUND, null, null);

                return;
            }
            if (ImportJobKind::Run !== $kind) {
                $target ??= throw new \LogicException('An undo or a restore names what it is for.');
                $this->proofs->carrying($proved, fn () => $this->unit($id, $accountId, fn (): array => ImportJobKind::Undo === $kind ? $this->undone($company, $target, $accountId) : $this->restored($company, $target, $accountId)));

                return;
            }
            $order = ImportOrder::ofOptions($declaration, $imported, $company, $options, $contentHash ?? throw new \LogicException('A file\'s job keeps its hash.'));
            $bytes = $this->jobs->bytesOf($id);
            $path = $this->scratch->path('import');
            try {
                if (false === @file_put_contents($path, $bytes)) {
                    throw $this->scratch->unprepared(null);
                }
                $this->proofs->carrying($proved, fn () => $this->unit($id, $accountId, fn (): array => $this->outcome($order, $path, $accountId)));
            } finally {
                @unlink($path);
            }
        });
    }

    /**
     * Runs the work and ends the job in one unit, keeping on the job what the work said and was not taken back: an
     * import kept, an undo or a restore done is never done twice, as a message handed out again finds its job ended.
     *
     * @param callable(): array{ImportJobStatus, ?string, array<string, mixed>|null} $work
     */
    private function unit(Uuid $id, Uuid $accountId, callable $work): void
    {
        $this->transactions->run(function () use ($id, $accountId, $work): void {
            $before = \count($this->effects->standing());
            [$status, $reason, $report] = $work();
            $said = EffectsAnswer::bounded(\array_slice($this->effects->standing(), $before));
            // A preview's or a refused unit is rolled back in the database only: the entity manager still holds what it
            // read and wrote as if kept. It is let go here, so that nothing a use case left unflushed can reach the
            // end's flush.
            $this->entityManager->clear();
            $this->ended($id, $accountId, $status, $reason, $report, $said);
        });
    }

    /** @return array{ImportJobStatus, ?string, array<string, mixed>|null} */
    private function undone(Company $company, Uuid $runId, Uuid $accountId): array
    {
        try {
            return [ImportJobStatus::Done, null, ImportAnswers::undone($this->undo->handle($company, $runId, $accountId))];
        } catch (ImportNotUndoable $refused) {
            return [ImportJobStatus::Refused, $refused->reason, ['stands' => $refused->stands]];
        } catch (UnknownImportRun) {
            return [ImportJobStatus::Refused, self::NOT_FOUND, null];
        } catch (StepUpRequired) {
            return [ImportJobStatus::StepUpRequired, self::STEP_UP_REQUIRED, null];
        }
    }

    /** @return array{ImportJobStatus, ?string, array<string, mixed>|null} */
    private function restored(Company $company, Uuid $removalId, Uuid $accountId): array
    {
        try {
            return [ImportJobStatus::Done, null, RemovalAnswers::described($this->restore->handle($company, $removalId, $accountId))];
        } catch (RemovalNoLongerPending $over) {
            return [ImportJobStatus::Refused, $over->reason, null];
        } catch (RemovalConflict $conflict) {
            return [ImportJobStatus::Refused, self::RESTORE_CONFLICT, ['table' => $conflict->table]];
        } catch (UnknownRecords) {
            return [ImportJobStatus::Refused, self::NOT_FOUND, null];
        } catch (StepUpRequired) {
            return [ImportJobStatus::StepUpRequired, self::STEP_UP_REQUIRED, null];
        }
    }

    /**
     * Ends the job and says so to whoever sent it, in one unit, whichever way it ended: their screen waits on it.
     *
     * @param array<string, mixed>|null       $report
     * @param list<array<string, mixed>>|null $effects
     */
    private function ended(Uuid $id, Uuid $accountId, ImportJobStatus $status, ?string $reason, ?array $report, ?array $effects): void
    {
        $this->transactions->run(function () use ($id, $accountId, $status, $reason, $report, $effects): void {
            $this->jobs->end($id, $status, $reason, $report, $effects, $this->clock->now());
            $this->liveChanges->stage(new LiveChange(self::KIND, $id, self::ENDED, null, null, forUserId: $accountId));
        });
    }

    /** @return array{ImportJobStatus, ?string, array<string, mixed>|null} */
    private function outcome(ImportOrder $order, string $path, Uuid $accountId): array
    {
        try {
            $report = $this->import->run(
                $order->declaration,
                $order->columns,
                $order->company,
                $this->reader->rows($path, $order->format, $order->encoding),
                $order->mode,
                $order->dryRun,
                $accountId,
                $order->contentHash,
                $order->switches,
                $order->pairing,
                $order->answers,
                $order->notation,
            );
        } catch (UnreadableSpreadsheet|UnreadableImport $refused) {
            return [ImportJobStatus::Refused, $refused->reason, ImportAnswers::unreadable($refused, $order->encoding)];
        } catch (StepUpRequired) {
            return [ImportJobStatus::StepUpRequired, self::STEP_UP_REQUIRED, null];
        }

        return [ImportJobStatus::Done, null, ImportAnswers::report($report, $order->encoding)];
    }
}
