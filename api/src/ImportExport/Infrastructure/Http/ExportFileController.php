<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Http;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\ImportExport\Application\Export\AlsoAsks;
use App\ImportExport\Application\Export\DeclaresMadeFile;
use App\ImportExport\Application\Export\ExportCatalogue;
use App\ImportExport\Application\Export\ExportQuery;
use App\ImportExport\Application\Export\ExportRefused;
use App\ImportExport\Application\Export\MadeFiles;
use App\ImportExport\Application\Export\UnknownExportSubject;
use App\ImportExport\Domain\Exception\ImportJobFileGone;
use App\ImportExport\Domain\Repository\ImportJobRepository;
use App\ImportExport\Domain\ValueObject\ImportJobKind;
use App\ImportExport\Domain\ValueObject\ImportJobStatus;
use App\ImportExport\Infrastructure\Messenger\RunImportJob;
use App\Shared\Application\Spreadsheet\SpreadsheetFormat;
use App\Shared\Application\Storage\StorageFull;
use App\Shared\Domain\Exception\InvalidFilter;
use App\Shared\Infrastructure\ApiPlatform\Output\Unavailable;
use App\Shared\Infrastructure\Http\BulkFile;
use App\Shared\Infrastructure\Storage\ScratchFiles;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * The file a list was written as by the import worker (`ExportController`), handed to the person who asked for it, and
 * to them alone, as long as they still may read the list: the permission and every one its screen also asks are judged
 * again, and who is at the screen is asked again, as for every file carrying the company out whole: the proof given when
 * the file was asked for may have lapsed while it was made, and the page then asks for it and fetches again. Each file
 * handed out is on record with what it held; the record's kind is `export`, which no screen reloads on.
 * A file the list's filters could not be made under answers the refusal the request would have, for the page to say;
 * so does a made file that could not be made of what it read once made, or a renderer that did not render.
 */
#[AsController]
final readonly class ExportFileController implements BulkFile, DeclaresAuditActions
{
    public function __construct(
        private ImportJobRepository $jobs,
        private ExportCatalogue $catalogue,
        private MadeFiles $made,
        private CompanyGuard $guard,
        private AuditTrail $audit,
        private ConfirmStepUp $stepUp,
    ) {
    }

    #[Route('/api/companies/{companyId}/export-jobs/{id}/file', name: 'api_export_file', requirements: ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'], defaults: ['_api_respond' => true], methods: ['GET'])]
    public function __invoke(string $companyId, string $id): Response
    {
        $companyPath = CompanyPath::identifier(['companyId' => $companyId], 'companyId');
        $account = $this->guard->account()->getId();
        $job = $this->jobs->ofIdFor($companyPath, Uuid::fromString($id), $account);
        if (null === $job || ImportJobKind::Export !== $job->getKind()) {
            throw new NotFoundHttpException('No such file of yours.');
        }
        $options = $job->getOptions();
        $format = \is_string($options['format'] ?? null) ? $options['format'] : '';
        $made = $job->isMadeFile();
        try {
            if ($made) {
                $company = $this->guard->companyForActing($companyPath, $this->made->declaration($job->getSubject())->permission());
                $declaration = $this->made->declarationFor($job->getSubject(), $company);
            } else {
                $company = $this->guard->companyForActing($companyPath, $this->catalogue->declaration($job->getSubject())->permission());
                $declaration = $this->catalogue->declarationFor($job->getSubject(), $company);
            }
        } catch (UnknownExportSubject $unknown) {
            throw new NotFoundHttpException($unknown->getMessage(), $unknown);
        }
        foreach ($declaration instanceof AlsoAsks ? $declaration->alsoAsks() : [] as $also) {
            if (!$this->guard->may($company, $also)) {
                throw new NotFoundHttpException('Not found.');
            }
        }
        $query = \is_array($options['query'] ?? null) ? $options['query'] : [];
        // A report the person may no longer read is no more theirs than when they asked: the same 404.
        if ($declaration instanceof DeclaresMadeFile && !$declaration->readable($company, new ExportQuery($query))) {
            throw new NotFoundHttpException('Not found.');
        }

        // Asked after the job and the permissions, so a file of someone else's still meets the same 404.
        if (!$this->stepUp->isRecent($account)) {
            return new JsonResponse(['error' => 'step_up_required'], Response::HTTP_FORBIDDEN);
        }

        $report = $job->getReport() ?? [];
        if (ImportJobStatus::Refused === $job->getStatus() && RunImportJob::FILTER_REFUSED === $job->getReason()) {
            $filter = $report['filter'] ?? null;
            $message = $report['message'] ?? null;
            throw ExportController::refused(new InvalidFilter(\is_string($filter) ? $filter : '', \is_string($message) ? $message : ''));
        }
        if (ImportJobStatus::Refused === $job->getStatus() && RunImportJob::FILE_REFUSED === $job->getReason()) {
            return ExportController::madeRefusal(ExportRefused::fromReport($report));
        }
        if (ImportJobStatus::Failed === $job->getStatus() && RunImportJob::RENDERER_UNAVAILABLE === $job->getReason()) {
            throw new Unavailable('The PDF could not be rendered; try again shortly.', Unavailable::RENDERER);
        }
        // A file the worker could not write answers what kept it, as one written inside the request would have.
        if (ImportJobStatus::Failed === $job->getStatus() && RunImportJob::STORAGE_FULL === $job->getReason()) {
            throw new StorageFull('The disk had no room left to prepare this file.');
        }
        if (ImportJobStatus::Failed === $job->getStatus() && RunImportJob::FILE_UNPREPARED === $job->getReason()) {
            throw new Unavailable(ScratchFiles::UNPREPARED, Unavailable::FILE);
        }
        if (ImportJobStatus::Done !== $job->getStatus()) {
            // Not made, or never to be: the job says why, and the page fetches only once it says done.
            throw new NotFoundHttpException('This file is not made.');
        }
        try {
            $bytes = $this->jobs->bytesOf($job->getId());
        } catch (ImportJobFileGone $gone) {
            throw new NotFoundHttpException('This file is no longer kept.', $gone);
        }

        // A made file says what it was made of; a list's names its own subject and the filters it was made under.
        $audited = $declaration instanceof DeclaresMadeFile ? $declaration->audited(new ExportQuery($query)) : ['subject' => $job->getSubject(), 'filters' => array_keys($query)];
        $this->audit->record(new AuditEntry('export', $company->getId(), 'export.downloaded', $account, ['subject' => $audited['subject'], 'format' => $format, 'filters' => $audited['filters']], $company->getId()));

        $response = new Response($bytes, Response::HTTP_OK, [
            'Content-Type' => ($declaration instanceof DeclaresMadeFile ? $declaration->mediaType($format) : SpreadsheetFormat::from($format)->mediaType()),
            'Cache-Control' => 'private, no-store',
        ]);
        $name = $job->getFileName() ?? $job->getSubject().'.'.$format;
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, self::fallback($name)));

        return $response;
    }

    /**
     * The name for a browser that reads no UTF-8 one, as a file sent from disk is given it: the name itself when it is
     * plain ASCII, so the header says it once, else each other character as « _ ».
     */
    private static function fallback(string $name): string
    {
        return preg_replace('/[^\x20-\x7e]|%/u', '_', $name) ?? '_';
    }

    public function auditActions(): array
    {
        return [
            'export.downloaded' => new Recorded('export', AuditScope::Company),
        ];
    }
}
