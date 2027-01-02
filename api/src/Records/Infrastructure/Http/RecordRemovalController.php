<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Infrastructure\Http;

use App\ModuleRegistry\Application\ModuleStates;
use App\Records\Application\Merge\MergeActor;
use App\Records\Application\Merge\MergeRecords;
use App\Records\Application\Merge\PreviewMerge;
use App\Records\Application\ReadRemovals;
use App\Records\Application\RecordCatalogue;
use App\Records\Application\RecordSubject;
use App\Records\Application\RemoveRecords;
use App\Records\Application\RestoreRecords;
use App\Records\Application\UnknownRecords;
use App\Records\Domain\ValueObject\RemovalKind;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Deleting records nothing names, merging records into one, « Récemment supprimés » and its restore, which undoes a
 * merge too. Each refusal answers a code the page translates. A subject no module declares, a module switched off and a missing write permission all answer the 404 a
 * stranger meets, as the subject's own resources do.
 */
#[AsController]
final readonly class RecordRemovalController
{
    /** Anyone who may read the company reaches the page; each delete then asks its subject's write permission. */
    private const string PERMISSION = 'company.read';

    public function __construct(
        private CompanyGuard $guard,
        private RecordCatalogue $catalogue,
        private ModuleStates $modules,
        private RemoveRecords $remove,
        private MergeRecords $merge,
        private RestoreRecords $restore,
        private ReadRemovals $read,
        private PreviewMerge $preview,
    ) {
    }

    #[Route('/api/companies/{companyId}/record-removals', name: 'api_record_removal_remove', defaults: ['_api_respond' => true], methods: ['POST'])]
    public function remove(Request $request, string $companyId): Response
    {
        try {
            $body = $request->toArray();
        } catch (\Throwable $unreadable) {
            throw new BadRequestHttpException('The body is a JSON object naming the subject and the ids to delete.', $unreadable);
        }
        try {
            $subject = $this->catalogue->subject(\is_string($body['subject'] ?? null) ? $body['subject'] : '');
        } catch (UnknownRecords $unknown) {
            throw new NotFoundHttpException($unknown->getMessage(), $unknown);
        }
        $company = $this->guard->companyForActing(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), $subject->removePermission);
        $this->moduleOn($company, $subject);

        return RemovalAnswers::answer(fn (): Response => new JsonResponse(RemovalAnswers::described($this->remove->handle($company, $this->narrowed($company, $subject), $body['ids'] ?? null, $this->guard->account()->getId())), Response::HTTP_CREATED));
    }

    #[Route('/api/companies/{companyId}/record-merges', name: 'api_record_removal_merge', defaults: ['_api_respond' => true], methods: ['POST'])]
    public function merge(Request $request, string $companyId): Response
    {
        try {
            $body = $request->toArray();
        } catch (\Throwable $unreadable) {
            throw new BadRequestHttpException('The body is a JSON object naming the subject, the record kept and the ids merged into it.', $unreadable);
        }
        try {
            $subject = $this->catalogue->subject(\is_string($body['subject'] ?? null) ? $body['subject'] : '');
        } catch (UnknownRecords $unknown) {
            throw new NotFoundHttpException($unknown->getMessage(), $unknown);
        }
        $company = $this->guard->companyForActing(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), $subject->removePermission);
        $this->moduleOn($company, $subject);

        return RemovalAnswers::answer(fn (): Response => new JsonResponse(RemovalAnswers::described($this->merge->handle($company, $subject, $body['keptId'] ?? null, $body['ids'] ?? null, new MergeActor($this->guard->account()->getId(), fn (string $permission): bool => $this->guard->may($company, $permission)))), Response::HTTP_CREATED));
    }

    /** What merging the records would move and leave, asked of the subject's remover as merging is. */
    #[Route('/api/companies/{companyId}/record-merges/preview', name: 'api_record_removal_merge_preview', defaults: ['_api_respond' => true], methods: ['GET'])]
    public function previewMerge(Request $request, string $companyId): Response
    {
        try {
            $subject = $this->catalogue->subject($request->query->getString('subject'));
        } catch (UnknownRecords $unknown) {
            throw new NotFoundHttpException($unknown->getMessage(), $unknown);
        }
        $company = $this->guard->companyForActing(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), $subject->removePermission);
        $this->moduleOn($company, $subject);
        $ids = $request->query->all()['ids'] ?? null;

        return RemovalAnswers::answer(fn (): Response => new JsonResponse($this->preview->handle($company, $subject, $ids, new MergeActor($this->guard->account()->getId(), fn (string $permission): bool => $this->guard->may($company, $permission)))));
    }

    #[Route('/api/companies/{companyId}/record-removals', name: 'api_record_removal_list', methods: ['GET'])]
    public function list(string $companyId): Response
    {
        $company = $this->company($companyId);
        $subjects = array_values(\array_map(fn (RecordSubject $subject): RecordSubject => $this->narrowed($company, $subject), array_filter($this->catalogue->subjects(), fn (RecordSubject $subject): bool => $this->mayWrite($company, $subject))));

        return new JsonResponse(\array_map(RemovalAnswers::described(...), $this->read->pending($company, $subjects)));
    }

    #[Route('/api/companies/{companyId}/record-removals/{removalId}/restore', name: 'api_record_removal_restore', methods: ['POST'])]
    public function restore(string $companyId, string $removalId): Response
    {
        // Whoever may delete takes it back as they deleted it, reading the company or not: the company is reached under
        // any write permission the bin could need, and this removal's own is asked once it is read.
        $writes = array_values(array_unique(\array_map(static fn (RecordSubject $subject): string => $subject->writePermission, array_values($this->catalogue->subjects()))));
        $company = $this->guard->companyForActingUnderAny(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), $writes);
        $id = CompanyPath::identifier(['removalId' => $removalId], 'removalId');

        return RemovalAnswers::answer(function () use ($company, $id): Response {
            $removal = $this->read->one($company, $id);
            $subject = $this->catalogue->subject($removal->getSubject());
            // What an import's undo took is put back on the import worker, `…/restore-job`, as the whole file it was.
            if (RemovalKind::Import === $removal->getKind() || !$this->mayWrite($company, $subject) || $this->read->isWithheld($company, $removal, $this->narrowed($company, $subject))) {
                throw new UnknownRecords('The person may not write what this delete took.');
            }

            return new JsonResponse(RemovalAnswers::described($this->restore->handle($company, $id, $this->guard->account()->getId())));
        });
    }

    private function company(string $companyId): Company
    {
        return $this->guard->companyForActing(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), self::PERMISSION);
    }

    /** The subject without the records whose kind takes a right the person lacks: those are answered as ones the company does not keep. */
    private function narrowed(Company $company, RecordSubject $subject): RecordSubject
    {
        return $subject->forWhoever(fn (string $right): bool => $this->guard->may($company, $right));
    }

    private function mayWrite(Company $company, RecordSubject $subject): bool
    {
        return $this->guard->may($company, $subject->writePermission) && (null === $subject->module || $this->modules->isEnabled($company->getId(), $subject->module));
    }

    private function moduleOn(Company $company, RecordSubject $subject): void
    {
        if (null !== $subject->module && !$this->modules->isEnabled($company->getId(), $subject->module)) {
            throw new NotFoundHttpException('The company keeps no such records.');
        }
    }
}
