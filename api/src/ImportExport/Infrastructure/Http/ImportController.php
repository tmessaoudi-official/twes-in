<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Http;

use App\Identity\Application\StepUp\StepUpRequired;
use App\ImportExport\Application\RunImport;
use App\ImportExport\Application\UnreadableImport;
use App\Shared\Application\Spreadsheet\SpreadsheetReader;
use App\Shared\Application\Spreadsheet\UnreadableSpreadsheet;
use App\Shared\Infrastructure\Http\LongRequest;
use App\Shared\Infrastructure\Http\ReceivedFile;
use App\Shared\Infrastructure\Submissions\Submissions;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Previews or imports one file (docs/SPEC.md § 7, 2026-09-17 and 2026-09-19): `file` a .csv or .xlsx, `mode` create or
 * upsert, `dryRun` 1 for the preview, `switches[]` each switch of the subject ticked, `choices[<switch>]` the answer of a
 * switch that is a choice (the company's when none is sent, else its first; 422 for one it does not offer), `pairing` a JSON object pairing
 * the file's own headings with column keys ('' for a column ignored), sent whole because a heading may hold any
 * character a form field's name would lose. A plain controller rather than a resource, because the body is a file.
 *
 * Stateless on purpose: the preview keeps nothing, and the import is the same file sent again without `dryRun`, so it is
 * checked against the data as it is when it runs, never against a preview another member's changes have overtaken.
 *
 * 200 answers what was done or would be; 422 a value sent refused (a violation on `file`, `mode`, `encoding`, `switches`,
 * `choices` or `pairing`, with its reason), a file refused whole (`error`, `columns`) or an import that stopped on
 * rejected rows (the report, `committed` false), in which case nothing was stored; 403 `step_up_required` an import
 * that changes what asks who is at the screen again (a vendor's bank details), kept nothing, and is sent again once
 * the person proved it.
 */
#[AsController]
final readonly class ImportController
{
    /** A file of a format the import does not read, refused on the file. */
    public const string FILE_FORMAT = ImportRequests::FILE_FORMAT;
    /** A value only the screen builds that is none the import offers, refused on its field. */
    public const string NOT_OFFERED = ImportRequests::NOT_OFFERED;

    public function __construct(
        private ImportRequests $requests,
        private RunImport $import,
        private SpreadsheetReader $reader,
        private CompanyGuard $guard,
        private LongRequest $time,
    ) {
    }

    #[Route('/api/companies/{companyId}/imports/{subject}', name: 'api_import', requirements: ['subject' => '[a-z-]+'], defaults: [Submissions::ROUTE_DEFAULT => true, '_api_respond' => true], methods: ['POST'])]
    public function __invoke(string $companyId, string $subject, Request $request, #[Autowire(service: 'profiler')] ?Profiler $profiler = null): Response
    {
        // Symfony's documented way to keep one action out of the profiler, which only development has (null elsewhere): it keeps
        // every query of the request, and saving them for 2000 rows ran past the memory limit after the answer was sent.
        $profiler?->disable();
        // One file is one unit of work, run inside this request.
        $this->time->lift();

        $order = $this->requests->read($companyId, $subject, $request);
        $encoding = $order->encoding;
        try {
            $report = $this->import->run(
                $order->declaration,
                $order->columns,
                $order->company,
                $this->reader->rows(ReceivedFile::of($request)->getPathname(), $order->format, $encoding),
                $order->mode,
                $order->dryRun,
                $this->guard->account()->getId(),
                $order->contentHash,
                $order->switches,
                $order->pairing,
                $order->answers,
                $order->notation,
            );
        } catch (UnreadableSpreadsheet $unreadable) {
            // error-codes: UnreadableSpreadsheet
            return new JsonResponse(['error' => $unreadable->reason, 'columns' => [], 'encoding' => $encoding?->value], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (UnreadableImport $refused) {
            // error-codes: UnreadableImport
            return new JsonResponse(['error' => $refused->reason, 'columns' => $refused->columns, 'limit' => $refused->limit, 'encoding' => $encoding?->value], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (StepUpRequired) {
            return new JsonResponse(['error' => 'step_up_required'], Response::HTTP_FORBIDDEN);
        }

        return new JsonResponse(
            ImportAnswers::report($report, $encoding),
            // A preview that finds rejected rows has done its job; an import that stopped on them has not.
            $order->dryRun || $report->committed ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
