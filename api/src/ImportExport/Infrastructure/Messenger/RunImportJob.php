<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Messenger;

use App\Identity\Application\StepUp\StepUpRequired;
use App\Identity\Infrastructure\StepUp\ProofsCarried;
use App\ImportExport\Application\Export\AlsoAsks;
use App\ImportExport\Application\Export\ExportCatalogue;
use App\ImportExport\Application\Export\ExportFiles;
use App\ImportExport\Application\Export\ExportQuery;
use App\ImportExport\Application\Export\ExportRefused;
use App\ImportExport\Application\Export\MadeFiles;
use App\ImportExport\Application\Export\UnknownExportSubject;
use App\ImportExport\Application\Export\UnwritableExport;
use App\ImportExport\Application\ImportCatalogue;
use App\ImportExport\Application\RunImport;
use App\ImportExport\Application\Undo\ImportNotRestored;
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
use App\Shared\Application\PdfRenderingFailed;
use App\Shared\Application\RecordChanged;
use App\Shared\Application\Spreadsheet\SpreadsheetFormat;
use App\Shared\Application\Spreadsheet\SpreadsheetReader;
use App\Shared\Application\Spreadsheet\UnreadableSpreadsheet;
use App\Shared\Application\Spreadsheet\UnwritableSpreadsheet;
use App\Shared\Application\Storage\StorageFull;
use App\Shared\Application\Transactions;
use App\Shared\Domain\Exception\InvalidFilter;
use App\Shared\Infrastructure\ApiPlatform\Output\Unavailable;
use App\Shared\Infrastructure\Doctrine\Meeting\TwoWritesMet;
use App\Shared\Infrastructure\Doctrine\OneMoment;
use App\Shared\Infrastructure\Effects\EffectsAnswer;
use App\Shared\Infrastructure\Effects\StagedEffects;
use App\Shared\Infrastructure\Storage\ScratchFiles;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use App\Tenancy\Infrastructure\Worker\ActingForCompany;
use App\Tenancy\Infrastructure\Worker\NoLongerActing;
use App\Texts\Application\TextsInForce;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\Uid\Uuid;

/**
 * Runs a job for its company and as the person who sent it, judged again now (they may have left, or their role
 * changed, or the company switched the subject's module off): a file sent to be imported or previewed, an import's
 * undo, the restore of what an undo took, each as its request would run it, or a list written as a file or a
 * selection printed, kept on the job for its person to fetch, which reads only what the
 * list's screen would show them. What the work said beyond its subject (`Effects`), which no answer carries from a
 * worker, is kept on the job for the screen waiting on it. What it writes itself, such as a record's « À vérifier », is
 * written as its request would have written it, in the language it was asked in and the company's own words.
 *
 * A file's run: The import is the one a request runs, unchanged: one unit of work per file,
 * a preview and a file with any rejected row rolled back whole. The job's end is stored inside that unit, so an import
 * kept is never kept twice: a message handed out again finds its job ended.
 *
 * A job is marked running, committed, before its run: one found running when its message comes again is a job whose
 * worker stopped holding it (killed, its machine switched off), ended as such rather than run again, since a file that
 * stops its worker would otherwise come back for ever. A run stopped by another write it met, rolled back whole, is made
 * again a few times. Anything else the run did not expect ends it as failed, so a person never waits on a job nothing
 * runs any more.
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
    /** A list's filter its file cannot be made under; the report names it, the file's address says it. */
    public const string FILTER_REFUSED = 'filter_refused';
    /** A module's file that could not be made of what it read once made; the report keeps the refusal, the fetch says it. */
    public const string FILE_REFUSED = 'file_refused';
    /** A module's file the renderer did not render, answered at its fetch as a moment to wait. */
    public const string RENDERER_UNAVAILABLE = 'renderer_unavailable';

    /** A list's file the disk had no room to write, answered at its fetch as the storage full. */
    public const string STORAGE_FULL = 'storage_full';

    /** A list's file that could not be written otherwise, answered at its fetch as a moment to wait. */
    public const string FILE_UNPREPARED = 'file_unprepared';
    /** Records written since in the way of a restore; the report names their table. */
    public const string RESTORE_CONFLICT = 'restore_conflict';
    /** Stock counted, gone out or held otherwise since the undo in the way of its import's restore; the report names where. */
    public const string RESTORE_STOCK_STANDS = 'restore_stock_stands';
    /** The live change a job's end is said as, to whoever sent it: the screen waiting on it reads it again. */
    public const string KIND = 'import_job';
    public const string ENDED = 'import_job.ended';

    /** How many times in all a run stopped by another write is made: past them what stops it is no passing moment. */
    private const int RUNS = 3;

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
        private ExportCatalogue $exports,
        private ExportFiles $files,
        private MadeFiles $made,
        private OneMoment $moment,
        private CompanyGuard $guard,
        private LocaleSwitcher $locale,
        private TextsInForce $texts,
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

        for ($run = 1; null !== $job && !$job->getStatus()->ended(); ++$run) {
            try {
                $this->texts->for($job->getCompany()->getId(), fn () => $this->locale->runWithLocale(self::language($job), fn () => $this->run($job)));

                return;
            } catch (NoLongerActing $refused) {
                $this->ended($job->getId(), $job->getAccountId(), ImportJobStatus::Refused, $refused->reason, null, null);

                return;
            } catch (\Throwable $failure) {
                // A flush that failed closed the entity manager, through which the end is written: it is opened again,
                // in place, so every service holding it writes through the new one. One refused before writing leaves it
                // open with the failed work still in it, which the end's flush would try again: that work is let go.
                if (!$this->entityManager->isOpen()) {
                    $this->registry->resetManager();
                } else {
                    $this->entityManager->clear();
                }
                $met = self::met($failure);
                if (null === $met || self::RUNS === $run) {
                    $this->logger->error('The import job {job} failed: {message}', ['job' => $job->getId()->toRfc4122(), 'message' => $failure->getMessage(), 'exception' => $failure]);
                    $this->ended($job->getId(), $job->getAccountId(), ImportJobStatus::Failed, self::FAILED, null, null);

                    return;
                }
                $this->logger->warning('The import job {job} met another write, {kind}: it is run again.', ['job' => $job->getId()->toRfc4122(), 'kind' => (new \ReflectionClass($met))->getShortName()]);
                // Read again with everything the run read, all of it let go: one whose unit was kept is found ended.
                $job = $this->jobs->ofId($message->jobId);
            }
        }
    }

    /**
     * What stopped the run when it was another write it met, which a second run gets past: the request of a person stopped
     * so is sent again, and nobody sends a job again. No form's version reaches a job, so a record changed since was read
     * by the job itself.
     */
    private static function met(\Throwable $failure): ?\Throwable
    {
        return $failure instanceof RecordChanged ? $failure : TwoWritesMet::under($failure);
    }

    /** The language the job was asked in, else the company's for a job kept before jobs kept theirs. */
    private static function language(ImportJob $job): string
    {
        return $job->language() ?? $job->getCompany()->getLocale();
    }

    /** @throws NoLongerActing */
    private function run(ImportJob $job): void
    {
        if (ImportJobKind::Export === $job->getKind()) {
            $this->exported($job);

            return;
        }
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
            $stock = $conflict->getPrevious();
            if ($stock instanceof ImportNotRestored) {
                return [ImportJobStatus::Refused, self::RESTORE_STOCK_STANDS, ['stands' => $stock->stands]];
            }

            return [ImportJobStatus::Refused, self::RESTORE_CONFLICT, ['table' => $conflict->table]];
        } catch (UnknownRecords) {
            return [ImportJobStatus::Refused, self::NOT_FOUND, null];
        } catch (StepUpRequired) {
            return [ImportJobStatus::StepUpRequired, self::STEP_UP_REQUIRED, null];
        }
    }

    /**
     * Writes the list as its sender asked, reading only what its screen would show them now: its permission and every
     * one the screen also asks, judged again, and the columns their permissions give (a cost to a cost reader alone).
     *
     * @throws NoLongerActing
     */
    private function exported(ImportJob $job): void
    {
        $subject = $job->getSubject();
        $options = $job->getOptions();
        $format = \is_string($options['format'] ?? null) ? $options['format'] : '';
        $query = new ExportQuery(\is_array($options['query'] ?? null) ? $options['query'] : [], $job->language());
        try {
            $permission = ($job->isMadeFile() ? $this->made->declaration($subject) : $this->exports->declaration($subject))->permission();
        } catch (UnknownExportSubject) {
            $this->ended($job->getId(), $job->getAccountId(), ImportJobStatus::Refused, self::NOT_FOUND, null, null);

            return;
        }
        $this->kept($job, $permission, $job->isMadeFile()
            ? fn (Company $company, string $path): ?array => $this->make($subject, $company, $query, $format, $path, self::language($job))
            : fn (Company $company, string $path): ?array => $this->write($subject, $company, $query, SpreadsheetFormat::from($format), $path));
    }

    /**
     * Makes a file in a scratch path for the company, as the job's sender, and keeps its bytes on the job: `$make`
     * writes it, or answers how the job ends without one.
     *
     * @param callable(Company, string): (array{ImportJobStatus, string, array<string, mixed>|null}|null) $make
     */
    private function kept(ImportJob $job, string $permission, callable $make): void
    {
        $id = $job->getId();
        $accountId = $job->getAccountId();
        try {
            $path = $this->scratch->path('twes-export-');
        } catch (StorageFull|Unavailable $unprepared) {
            $this->ended($id, $accountId, ImportJobStatus::Failed, self::unprepared($unprepared), null, null);

            return;
        }
        try {
            $ended = $this->acting->run($job->getCompany()->getId(), $accountId, $permission, static function (Company $company) use ($make, $path): array {
                $refused = $make($company, $path);
                if (null !== $refused) {
                    return [...$refused, null];
                }
                $made = @file_get_contents($path);
                if (false === $made) {
                    throw new UnwritableExport('The file written could not be read back.');
                }

                return [ImportJobStatus::Done, null, ['bytes' => \strlen($made)], $made];
            });
        } catch (UnwritableSpreadsheet|UnwritableExport $failure) {
            // Read while the file is still there: what kept it is the room left on the disk, or anything else.
            $ended = [ImportJobStatus::Failed, self::unprepared($this->scratch->unprepared($failure)), null, null];
        } finally {
            @unlink($path);
        }
        [$status, $reason, $report, $made] = $ended;
        $this->ended($id, $accountId, $status, $reason, $report, null, $made);
    }

    /**
     * A list's file, under what its screen also asks.
     *
     * @return array{ImportJobStatus, string, array<string, mixed>|null}|null
     */
    private function write(string $subject, Company $company, ExportQuery $query, SpreadsheetFormat $format, string $path): ?array
    {
        try {
            $declaration = $this->exports->declarationFor($subject, $company);
        } catch (UnknownExportSubject) {
            return [ImportJobStatus::Refused, self::NOT_FOUND, null];
        }
        foreach ($declaration instanceof AlsoAsks ? $declaration->alsoAsks() : [] as $also) {
            if (!$this->guard->may($company, $also)) {
                return [ImportJobStatus::Refused, self::NOT_FOUND, null];
            }
        }
        try {
            // Read a page at a time while people go on working: every page sees the list as the first one did.
            $this->moment->read(fn () => $this->files->write($declaration, $subject, $company, $query, $format, $path));
        } catch (InvalidFilter $refused) {
            return [ImportJobStatus::Refused, self::FILTER_REFUSED, $refused->report()];
        }

        return null;
    }

    /**
     * A module's file, made of what it reads as it stands now: that may have changed since it was asked for.
     *
     * @return array{ImportJobStatus, string, array<string, mixed>|null}|null
     */
    private function make(string $subject, Company $company, ExportQuery $query, string $format, string $path, string $language): ?array
    {
        try {
            $declaration = $this->made->declarationFor($subject, $company);
            // What the person may no longer read is not made: their fetch answers it as nothing of theirs.
            if (!$declaration->readable($company, $query)) {
                return [ImportJobStatus::Refused, self::NOT_FOUND, null];
            }
            $declaration->make($company, $query, $format, $path, $language);
        } catch (UnknownExportSubject) {
            return [ImportJobStatus::Refused, self::NOT_FOUND, null];
        } catch (ExportRefused $refused) {
            return [ImportJobStatus::Refused, self::FILE_REFUSED, $refused->report()];
        } catch (PdfRenderingFailed $failure) {
            $this->logger->warning('A made file was not rendered.', ['exception' => $failure]);

            return [ImportJobStatus::Failed, self::RENDERER_UNAVAILABLE, null];
        }

        return null;
    }

    private static function unprepared(StorageFull|Unavailable $unprepared): string
    {
        return $unprepared instanceof StorageFull ? self::STORAGE_FULL : self::FILE_UNPREPARED;
    }

    /**
     * Ends the job and says so to whoever sent it, in one unit, whichever way it ended: their screen waits on it.
     *
     * @param array<string, mixed>|null       $report
     * @param list<array<string, mixed>>|null $effects
     */
    private function ended(Uuid $id, Uuid $accountId, ImportJobStatus $status, ?string $reason, ?array $report, ?array $effects, ?string $made = null): void
    {
        $this->transactions->run(function () use ($id, $accountId, $status, $reason, $report, $effects, $made): void {
            $this->jobs->end($id, $status, $reason, $report, $effects, $this->clock->now(), $made);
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
