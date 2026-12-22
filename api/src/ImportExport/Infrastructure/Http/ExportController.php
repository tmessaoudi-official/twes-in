<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Http;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Identity\Infrastructure\Security\SecurityUser;
use App\ImportExport\Application\Export\AlsoAsks;
use App\ImportExport\Application\Export\ExportCatalogue;
use App\ImportExport\Application\Export\ExportFiles;
use App\ImportExport\Application\Export\ExportQuery;
use App\ImportExport\Application\Export\ExportRefused;
use App\ImportExport\Application\Export\MadeFiles;
use App\ImportExport\Application\Export\UnknownExportSubject;
use App\ImportExport\Domain\Model\ImportJob;
use App\ImportExport\Domain\Repository\ImportJobRepository;
use App\ImportExport\Infrastructure\Messenger\ImportToRun;
use App\Shared\Application\Spreadsheet\SpreadsheetFormat;
use App\Shared\Application\Transactions;
use App\Shared\Domain\Exception\InvalidFilter;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Shared\Infrastructure\Submissions\Submissions;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * A list as a file, under the search, filters and order its screen shows (docs/SPEC.md § 7, 2026-09-17 and row 60),
 * written by the import worker (docs/SPEC.md § 7, 2026-09-19 (3)): a list of any length takes longer than a request has.
 * The request checks what it can know (the subject, the permission and every one its screen also asks, the period a file
 * is named after, then the proof of who is at the screen) and answers 202 with the job, where its screen waits, and the
 * address the file is fetched from once made (`ExportFileController`).
 *
 * A file a module declares (`DeclaresMadeFile`), a selection printed as `{subject}.pdf` or `.zip`, is asked for and made
 * the same way: what it cannot be made of is refused before the proof is asked, and the worker reads it again as it makes it.
 *
 * A whole list leaves the company in one file, so it waits for the person to have proved who they are in the last few
 * minutes (docs/SPEC.md § 7, audit H-b2); the proof is judged here, when asked, and the file handed out is recorded when
 * fetched.
 */
#[AsController]
final readonly class ExportController
{
    public function __construct(
        private ExportCatalogue $catalogue,
        private ExportFiles $files,
        private MadeFiles $made,
        private CompanyGuard $guard,
        private Security $security,
        private ConfirmStepUp $stepUp,
        private ImportJobRepository $jobs,
        private Transactions $transactions,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {
    }

    // API Platform answers this route's errors as it answers a resource's, so a refused filter is a violation a page reads.
    #[Route('/api/companies/{companyId}/exports/{subject}.{format}', name: 'api_export', requirements: ['subject' => '[a-z-]+', 'format' => 'csv|xlsx|pdf|zip|xml'], defaults: [Submissions::ROUTE_DEFAULT => true, '_api_respond' => true], methods: ['POST'])]
    public function __invoke(Request $request, string $companyId, string $subject, string $format): Response
    {
        if ($this->made->offers($subject, $format)) {
            return $this->madeFile($request, $companyId, $subject, $format);
        }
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
        $query = $request->query->all();
        // The period the file is named after is read before the proof: nobody proves who they are only to be told no.
        try {
            $fileName = $this->files->name($declaration, $subject, new ExportQuery($query), SpreadsheetFormat::from($format));
        } catch (InvalidFilter $refused) {
            throw self::refused($refused);
        }
        // Asked after the company and the permission, so a stranger still meets the same 404 as for any company of others.
        if (!$this->stepUp->isRecent($account->getId())) {
            return new JsonResponse(['error' => 'step_up_required'], Response::HTTP_FORBIDDEN);
        }

        return $this->queued(ImportJob::export(Uuid::v7(), $company, $subject, $account->getId(), $format, $query, $fileName, $request->getLocale(), true, $this->clock->now()), $company);
    }

    private function madeFile(Request $request, string $companyId, string $subject, string $format): Response
    {
        try {
            $permission = $this->made->declaration($subject)->permission();
            $company = $this->guard->companyForActing(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), $permission);
            $declaration = $this->made->declarationFor($subject, $company);
        } catch (UnknownExportSubject $unknown) {
            throw new NotFoundHttpException($unknown->getMessage(), $unknown);
        }
        $account = $this->security->getUser();
        if (!$account instanceof SecurityUser) {
            // companyForActing has already refused anyone not signed in, so this is a contradiction, not a user error.
            throw new \LogicException('A made file runs behind the firewall.');
        }
        $query = $request->query->all();
        if (!$declaration->readable($company, new ExportQuery($query))) {
            throw new NotFoundHttpException('Not found.');
        }
        // What the file reads is read before the proof, as the screen's own check reads it.
        try {
            $asked = $declaration->asked($company, new ExportQuery($query), $format);
        } catch (ExportRefused $refused) {
            return self::madeRefusal($refused);
        }
        // Asked after the company and the permission, so a stranger still meets the same 404 as for any company of others.
        if (!$this->stepUp->isRecent($account->getId())) {
            return new JsonResponse(['error' => 'step_up_required'], Response::HTTP_FORBIDDEN);
        }

        // The worker writes its words in the language the person asked in, as the request would have answered.
        return $this->queued(ImportJob::madeFile(Uuid::v7(), $company, $subject, $account->getId(), $format, $asked->query, $asked->fileName, $request->getLocale(), true, $this->clock->now()), $company);
    }

    private function queued(ImportJob $job, Company $company): JsonResponse
    {
        // The job and its message are kept together: a job is never left waiting for a message that was not sent.
        $this->transactions->run(function () use ($job): void {
            $this->jobs->add($job, null);
            $this->bus->dispatch(new ImportToRun($job->getId()));
        });
        $id = $job->getId()->toRfc4122();

        return new JsonResponse([
            'id' => $id,
            'job' => \sprintf('/api/companies/%s/import-jobs/%s', $company->getId()->toRfc4122(), $id),
            'file' => \sprintf('/api/companies/%s/export-jobs/%s/file', $company->getId()->toRfc4122(), $id),
        ], Response::HTTP_ACCEPTED);
    }

    /**
     * A filter the file cannot be made under: retrying would meet it again, so the page says to change the filter, with
     * the reason and the numbers it carries (a period longer than the operator lets a file cover names its days).
     */
    public static function refused(InvalidFilter $refused): ValidationException
    {
        return DomainRule::refused($refused->filter, $refused->getMessage(), $refused->refusal, $refused->params, $refused);
    }

    /**
     * What a made file cannot be made of: the answer its own screen reads where it has one, else a refusal on the
     * parameter it names or on the whole request.
     *
     * @throws ValidationException
     */
    public static function madeRefusal(ExportRefused $refused): JsonResponse
    {
        if (null !== $refused->answer) {
            // refusal-shape: a made file's own answer, as the TEJ declaration's lists the payments holding it back.
            return new JsonResponse($refused->answer, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        throw DomainRule::refused($refused->field ?? DomainRule::WHOLE_REQUEST, $refused->getMessage(), $refused->reason, $refused->params, $refused);
    }
}
