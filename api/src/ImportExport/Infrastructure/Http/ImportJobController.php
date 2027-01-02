<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Http;

use App\Identity\Application\StepUp\ConfirmStepUp;
use App\ImportExport\Application\ImportCatalogue;
use App\ImportExport\Domain\Model\ImportJob;
use App\ImportExport\Domain\Repository\ImportJobRepository;
use App\ImportExport\Domain\ValueObject\ImportJobKind;
use App\ImportExport\Infrastructure\Messenger\ImportToRun;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Http\ReceivedFile;
use App\Shared\Infrastructure\Submissions\Submissions;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * A file sent to be imported or previewed as a job the worker runs (docs/SPEC.md § 7, 2026-09-19 (3)): the request
 * checks it as an import run at once is checked (`ImportRequests`) and answers 202 with the job's id; the job says
 * where it stands and, once ended, what came of it, in the report an import run at once answers. Whether the person
 * had proved who is at the screen is judged here, when the file is sent, and carried by the job. Only whoever sent a
 * job reads it.
 */
#[AsController]
final readonly class ImportJobController
{
    public function __construct(
        private ImportRequests $requests,
        private ImportCatalogue $catalogue,
        private ExportJobReader $exportReader,
        private ImportJobRepository $jobs,
        private CompanyGuard $guard,
        private ConfirmStepUp $stepUp,
        private Transactions $transactions,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {
    }

    #[Route('/api/companies/{companyId}/import-jobs/{subject}', name: 'api_import_job_send', requirements: ['subject' => '[a-z-]+'], defaults: [Submissions::ROUTE_DEFAULT => true, '_api_respond' => true], methods: ['POST'])]
    public function send(string $companyId, string $subject, Request $request): Response
    {
        $order = $this->requests->read($companyId, $subject, $request);
        $file = ReceivedFile::of($request);
        $bytes = file_get_contents($file->getPathname());
        if (false === $bytes) {
            throw new \RuntimeException('A file already read could not be read again.');
        }
        $account = $this->guard->account()->getId();
        $job = new ImportJob(Uuid::v7(), $order->company, $order->declaration->key(), $account, $order->options(), $file->getClientOriginalName(), $order->contentHash, $request->getLocale(), $this->stepUp->isRecent($account), $this->clock->now());
        // The job and its message are kept together: a job is never left waiting for a message that was not sent.
        $this->transactions->run(function () use ($job, $bytes): void {
            $this->jobs->add($job, $bytes);
            $this->bus->dispatch(new ImportToRun($job->getId()));
        });

        return new JsonResponse(['id' => $job->getId()->toRfc4122()], Response::HTTP_ACCEPTED);
    }

    #[Route('/api/companies/{companyId}/import-jobs/{id}', name: 'api_import_job_read', requirements: ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'], methods: ['GET'])]
    public function read(string $companyId, string $id): Response
    {
        $company = CompanyPath::identifier(['companyId' => $companyId], 'companyId');
        $job = $this->jobs->ofIdFor($company, Uuid::fromString($id), $this->guard->account()->getId())
            ?? throw new NotFoundHttpException('No such import job of yours.');
        // Read as its subject is imported, or listed for a list's file: who may no longer do so there no longer reads
        // what came of it.
        if (ImportJobKind::Export === $job->getKind()) {
            $this->exportReader->read($job, $company);
        } else {
            $this->guard->companyForActing($company, $this->catalogue->declaration($job->getSubject())->permission());
        }

        return new JsonResponse([
            'id' => $job->getId()->toRfc4122(),
            'kind' => $job->getKind()->value,
            'subject' => $job->getSubject(),
            'fileName' => $job->getFileName(),
            'status' => $job->getStatus()->value,
            'reason' => $job->getReason(),
            'report' => self::contracted($job->getReport()),
            // As an answer's `X-Effects` says them, their figures an object even when there are none.
            'effects' => \array_map(static fn (array $effect): array => ['kind' => $effect['kind'] ?? null, 'id' => $effect['id'] ?? null, 'params' => (object) (\is_array($effect['params'] ?? null) ? $effect['params'] : [])] + $effect, $job->getEffects() ?? []),
            'createdAt' => $job->getCreatedAt()->format(\DATE_ATOM),
            'endedAt' => $job->getEndedAt()?->format(\DATE_ATOM),
        ]);
    }

    /**
     * The report as the contract declares it: what a rejection or a note names is an object even when it names nothing,
     * where PHP writes an empty array as a list.
     *
     * @param array<string, mixed>|null $report
     *
     * @return array<string, mixed>|null
     */
    private static function contracted(?array $report): ?array
    {
        foreach (['rejected', 'notes', 'changesNoted'] as $list) {
            if (\is_array($report[$list] ?? null)) {
                $report[$list] = \array_map(static fn (mixed $row): mixed => \is_array($row) && [] === ($row['params'] ?? null) ? [...$row, 'params' => new \stdClass()] : $row, $report[$list]);
            }
        }

        return $report;
    }
}
