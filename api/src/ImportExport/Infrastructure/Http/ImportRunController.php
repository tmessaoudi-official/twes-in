<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Http;

use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Identity\Application\StepUp\StepUpRequired;
use App\ImportExport\Application\ImportCatalogue;
use App\ImportExport\Application\Undo\ImportNotUndoable;
use App\ImportExport\Application\Undo\ReadImportRuns;
use App\ImportExport\Application\Undo\UndoImport;
use App\ImportExport\Application\Undo\UnknownImportRun;
use App\ImportExport\Application\UnknownImportSubject;
use App\ImportExport\Domain\Model\ImportJob;
use App\ImportExport\Domain\Repository\ImportJobRepository;
use App\ImportExport\Domain\Repository\ImportRunRepository;
use App\ImportExport\Domain\ValueObject\ImportJobKind;
use App\ImportExport\Infrastructure\Messenger\ImportToRun;
use App\ModuleRegistry\Application\ModuleStates;
use App\Records\Application\ReadRemovals;
use App\Records\Application\RecordCatalogue;
use App\Records\Application\RestoreRecords;
use App\Records\Application\UnknownRecords;
use App\Records\Domain\ValueObject\RemovalKind;
use App\Records\Infrastructure\Http\RemovalAnswers;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Http\LongRequest;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * « Imports récents » and « Annuler cet import ». An import into a subject the person may not write, or whose module
 * the company switched off, answers the 404 a stranger meets, as each subject's own resources and deletes do.
 *
 * The undo answers 200 with what it did; 409 `import_undone` once taken back, `import_final` once its day is over;
 * 403 `step_up_required` without a proof given again a few minutes ago.
 *
 * The undo, and the bin's restore of what an undo took, are also sent to the import worker as a job (`ImportJob`): the
 * request refuses at once what it can know (the same answers), then answers 202 with the job's id, the same job while
 * it is queued or running; the job keeps what the undo or the restore answers, or its refusal, once it ends.
 */
#[AsController]
final readonly class ImportRunController
{
    /** Anyone who may read the company reaches the list; each import shows only to whoever may write its subject. */
    private const string PERMISSION = 'company.read';

    public function __construct(
        private CompanyGuard $guard,
        private ImportCatalogue $catalogue,
        private ReadImportRuns $read,
        private UndoImport $undo,
        private ModuleStates $modules,
        private LongRequest $time,
        private RestoreRecords $restore,
        private ReadRemovals $removals,
        private RecordCatalogue $records,
        private ImportRunRepository $runs,
        private ImportJobRepository $jobs,
        private ConfirmStepUp $stepUp,
        private Transactions $transactions,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/api/companies/{companyId}/import-runs', name: 'api_import_runs', methods: ['GET'])]
    public function list(string $companyId): Response
    {
        $company = $this->company($companyId);
        $subjects = array_values(array_filter($this->catalogue->keys(), fn (string $key): bool => $this->mayWrite($company, $key)));

        return new JsonResponse(array_map(static fn (array $recent): array => [
            'id' => $recent['run']->getId()->toRfc4122(),
            'subject' => $recent['run']->getSubject(),
            'at' => $recent['run']->getAt()->format(\DATE_ATOM),
            'by' => $recent['by'],
            'created' => $recent['run']->getCreated(),
            'updated' => $recent['run']->getUpdated(),
            'undoableUntil' => $recent['undoableUntil']->format(\DATE_ATOM),
            'undoneAt' => $recent['run']->getUndoneAt()?->format(\DATE_ATOM),
        ], $this->read->recent($company, $subjects)));
    }

    #[Route('/api/companies/{companyId}/import-runs/{runId}/undo', name: 'api_import_run_undo', methods: ['POST'])]
    public function undo(string $companyId, string $runId): Response
    {
        $company = $this->company($companyId);
        $id = CompanyPath::identifier(['runId' => $runId], 'runId');
        // The undo takes back every row the file wrote, in this request.
        $this->time->lift();

        return $this->undoAnswer(function () use ($company, $id): Response {
            $this->mayUndo($company, $id);

            return new JsonResponse(ImportAnswers::undone($this->undo->handle($company, $id, $this->guard->account()->getId())));
        });
    }

    #[Route('/api/companies/{companyId}/import-runs/{runId}/undo-job', name: 'api_import_run_undo_job', methods: ['POST'])]
    public function undoJob(string $companyId, string $runId): Response
    {
        $company = $this->company($companyId);
        $id = CompanyPath::identifier(['runId' => $runId], 'runId');

        return $this->undoAnswer(function () use ($company, $id): Response {
            $this->mayUndo($company, $id);
            $account = $this->guard->account()->getId();
            $run = $this->undo->refusing($company, $id, $account);

            return $this->queued($company, $account, ImportJobKind::Undo, $id, static fn (Uuid $job, \DateTimeImmutable $now): ImportJob => ImportJob::undo($job, $company, $run->getSubject(), $account, $id, true, $now));
        });
    }

    /** The bin's restore of what an import's undo took, on the worker; a delete of any other kind is none of these. */
    #[Route('/api/companies/{companyId}/record-removals/{removalId}/restore-job', name: 'api_import_restore_job', methods: ['POST'])]
    public function restoreJob(string $companyId, string $removalId): Response
    {
        // Reached as the bin's restore is, under any permission an import could need, the import's own asked once read.
        $writes = array_values(array_unique(array_map(fn (string $key): string => $this->catalogue->declaration($key)->permission(), $this->catalogue->keys())));
        $company = $this->guard->companyForActingUnderAny(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), $writes);
        $id = CompanyPath::identifier(['removalId' => $removalId], 'removalId');

        return RemovalAnswers::answer(function () use ($company, $id): Response {
            // Read as the bin's restore reads it, so a delete put back already says so rather than 404.
            $removal = $this->removals->one($company, $id);
            $recordSubject = $this->records->subject($removal->getSubject());
            if (RemovalKind::Import !== $removal->getKind() || !$this->guard->may($company, $recordSubject->writePermission) || (null !== $recordSubject->module && !$this->modules->isEnabled($company->getId(), $recordSubject->module))) {
                throw new UnknownRecords('No import\'s undo of this company that the person may put back made this delete.');
            }
            $account = $this->guard->account()->getId();
            $this->restore->refusing($company, $id, $account);
            $run = $this->runs->ofUndoRemoval($company->getId(), $id);
            if (null === $run || !$this->mayWrite($company, $run->getSubject())) {
                throw new UnknownRecords('No import\'s undo of this company that the person may put back made this delete.');
            }
            $proved = $this->stepUp->isRecent($account);

            return $this->queued($company, $account, ImportJobKind::Restore, $id, static fn (Uuid $job, \DateTimeImmutable $now): ImportJob => ImportJob::restore($job, $company, $run->getSubject(), $account, $id, $proved, $now));
        });
    }

    /**
     * The person's job for this target while it is queued or running, or a new one sent to the worker with its message.
     *
     * @param callable(Uuid, \DateTimeImmutable): ImportJob $made
     */
    private function queued(Company $company, Uuid $account, ImportJobKind $kind, Uuid $target, callable $made): Response
    {
        $job = $this->transactions->run(function () use ($company, $account, $kind, $target, $made): ImportJob {
            $live = $this->jobs->liveFor($company->getId(), $account, $kind, $target);
            if (null !== $live) {
                return $live;
            }
            $job = $made(Uuid::v7(), $this->clock->now());
            // The job and its message are kept together: a job is never left waiting for a message that was not sent.
            $this->jobs->add($job, null);
            $this->bus->dispatch(new ImportToRun($job->getId()));

            return $job;
        });

        return new JsonResponse(['id' => $job->getId()->toRfc4122()], Response::HTTP_ACCEPTED);
    }

    /** @throws UnknownImportRun when the company has no such import, or the person may not write what it wrote */
    private function mayUndo(Company $company, Uuid $runId): void
    {
        if (!$this->mayWrite($company, $this->read->subjectOf($company, $runId))) {
            throw new UnknownImportRun('The person may not write what this import wrote.');
        }
    }

    /** @param callable(): Response $work */
    private function undoAnswer(callable $work): Response
    {
        try {
            return $work();
        } catch (UnknownImportRun $absent) {
            throw new NotFoundHttpException($absent->getMessage(), $absent);
        } catch (ImportNotUndoable $refused) {
            // error-codes: ImportNotUndoable
            return new JsonResponse(['error' => $refused->reason, 'stands' => $refused->stands], Response::HTTP_CONFLICT);
        } catch (StepUpRequired) {
            return new JsonResponse(['error' => 'step_up_required'], Response::HTTP_FORBIDDEN);
        }
    }

    private function company(string $companyId): Company
    {
        return $this->guard->companyForActing(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), self::PERMISSION);
    }

    /** Whether the person may write the subject, in a company whose module for it is on. */
    private function mayWrite(Company $company, string $subject): bool
    {
        try {
            $declaration = $this->catalogue->declaration($subject);
        } catch (UnknownImportSubject) {
            return false;
        }

        return $this->modules->isEnabled($company->getId(), $declaration->module()) && $this->guard->may($company, $declaration->permission());
    }
}
