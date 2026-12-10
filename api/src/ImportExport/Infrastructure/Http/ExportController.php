<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Http;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Identity\Infrastructure\Security\SecurityUser;
use App\ImportExport\Application\Export\AlsoAsks;
use App\ImportExport\Application\Export\ExportCatalogue;
use App\ImportExport\Application\Export\ExportQuery;
use App\ImportExport\Application\Export\ExportsAPeriod;
use App\ImportExport\Application\Export\UnknownExportSubject;
use App\ImportExport\Application\ImportCatalogue;
use App\ImportExport\Application\ImportColumn;
use App\Shared\Application\Spreadsheet\SpreadsheetFormat;
use App\Shared\Application\Spreadsheet\SpreadsheetWriter;
use App\Shared\Application\Spreadsheet\UnwritableSpreadsheet;
use App\Shared\Domain\Exception\InvalidFilter;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Shared\Infrastructure\Http\BulkFile;
use App\Shared\Infrastructure\Storage\ScratchFiles;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A list as a file, under the search, filters and order its screen shows (docs/SPEC.md § 7, 2026-09-17 and row 60). A
 * plain controller rather than a resource: the answer is bytes, not JSON. The file is written to disk row by row and
 * served from there, so a list of any length costs one row of memory, and removed once sent.
 *
 * A whole list leaves the company in one file, so it waits for the person to have proved who they are in the last few
 * minutes (docs/SPEC.md § 7, audit H-b2), and every file handed out is on record with what it held. The record's kind is
 * `export`, which no screen reloads on.
 */
#[AsController]
final readonly class ExportController implements BulkFile, DeclaresAuditActions
{
    public function __construct(
        private ExportCatalogue $catalogue,
        private ImportCatalogue $imports,
        private SpreadsheetWriter $writer,
        private CompanyGuard $guard,
        private Security $security,
        private ConfirmStepUp $stepUp,
        private AuditTrail $audit,
        private ScratchFiles $scratch,
    ) {
    }

    // API Platform answers this route's errors as it answers a resource's, so a refused filter is a violation a page reads.
    #[Route('/api/companies/{companyId}/exports/{subject}.{format}', name: 'api_export', requirements: ['subject' => '[a-z-]+', 'format' => 'csv|xlsx'], defaults: ['_api_respond' => true], methods: ['GET'])]
    public function __invoke(Request $request, string $companyId, string $subject, string $format): Response
    {
        try {
            $permission = $this->catalogue->declaration($subject)->permission();
            $company = $this->guard->companyForActing(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), $permission);
            $declaration = $this->catalogue->declarationFor($subject, $company);
        } catch (UnknownExportSubject $unknown) {
            throw new NotFoundHttpException($unknown->getMessage(), $unknown);
        }
        // Each further permission the list's screen asks is asked here too, refused as that screen refuses it.
        foreach ($declaration instanceof AlsoAsks ? $declaration->alsoAsks() : [] as $also) {
            if (!$this->guard->may($company, $also)) {
                throw new NotFoundHttpException('Not found.');
            }
        }

        $account = $this->security->getUser();
        if (!$account instanceof SecurityUser) {
            // companyForActing has already refused anyone not signed in, so this is a contradiction, not a user error.
            throw new \LogicException('An export runs behind the firewall.');
        }
        // Asked after the company and the permission, so a stranger still meets the same 404 as for any company of others.
        if (!$this->stepUp->isRecent($account->getId())) {
            return new JsonResponse(['error' => 'step_up_required'], Response::HTTP_FORBIDDEN);
        }

        $spreadsheet = SpreadsheetFormat::from($format);
        // The writer's contract is a path, because a .xlsx is a zip archive and a zip has to be seekable.
        $path = $this->scratch->path('twes-export-');

        try {
            $query = new ExportQuery($request->query->all());
            // A file always asked for a period is named after it, its period read before a row is, so one refused is said as a filter.
            $fileName = $declaration instanceof ExportsAPeriod
                ? $declaration->period($query)->fileName($subject, $spreadsheet)
                : \sprintf('%s.%s', $subject, $spreadsheet->extension());
            $columns = $declaration->columns($company);
            $rows = (static function () use ($declaration, $company, $query, $columns): \Generator {
                yield $columns;
                yield from $declaration->rows($company, $query);
            })();
            $this->writer->write($path, $spreadsheet, $rows, $this->codesOf($subject, $company, $columns));
        } catch (UnwritableSpreadsheet $failure) {
            @unlink($path);
            // The writer reads the rows lazily and wraps whatever stops it: a filter the list does not have is the caller's.
            if ($failure->getPrevious() instanceof InvalidFilter) {
                throw self::refused($failure->getPrevious());
            }
            throw $this->scratch->unprepared($failure);
        } catch (InvalidFilter $refused) {
            @unlink($path);
            throw self::refused($refused);
        } catch (\Throwable $failure) {
            @unlink($path);
            throw $failure;
        }

        $this->audit->record(new AuditEntry('export', $company->getId(), 'export.downloaded', $account->getId(), ['subject' => $subject, 'format' => $format, 'filters' => array_keys($request->query->all())], $company->getId()));

        $response = new BinaryFileResponse($path, Response::HTTP_OK, [
            'Content-Type' => $spreadsheet->mediaType(),
            'Cache-Control' => 'private, no-store',
        ]);
        $response->setContentDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $fileName);
        $response->deleteFileAfterSend();

        return $response;
    }

    /**
     * The columns kept as typed: a file of a subject that is also imported is one a person edits and imports back, so
     * its codes are formatted as Text, as the template formats them, and a « 0012 » typed there comes back as typed.
     *
     * @param list<string> $columns
     *
     * @return list<int>
     */
    private function codesOf(string $subject, Company $company, array $columns): array
    {
        if (!\in_array($subject, $this->imports->keys(), true)) {
            return [];
        }
        // Read from the declaration: the export's own module was checked before a row was read.
        $imported = $this->imports->declaration($subject)->subjectFor($company)->columns;
        $codes = array_map(static fn (ImportColumn $column): string => $column->key, array_filter($imported, static fn (ImportColumn $column): bool => $column->code));

        return array_keys(array_intersect($columns, $codes));
    }

    /**
     * A filter the file cannot be made under: retrying would meet it again, so the page says to change the filter. The
     * screens check their own filters first, so this is an address kept from before or typed by hand.
     */
    private static function refused(InvalidFilter $refused): ValidationException
    {
        return DomainRule::refused($refused->filter, $refused->getMessage(), 'filter_refused', previous: $refused);
    }

    public function auditActions(): array
    {
        return [
            'export.downloaded' => new Recorded('export', AuditScope::Company),
        ];
    }
}
