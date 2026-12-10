<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Http;

use App\Files\Application\AttachmentRefused;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Shared\Infrastructure\Http\ReceivedFile;
use App\Tenancy\Application\Company\CompanyLogo;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Resource\CompanyProfileResource;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A company's logo, sent as a multipart part named `file` (company.settings), given back as its bytes to any member
 * (company.read), removed and put back (company.settings). Plain controllers rather than resources: bytes, not JSON. Documented
 * in CompanyLogoOpenApi.
 */
#[AsController]
final readonly class CompanyLogoController
{
    public function __construct(private CompanyLogo $logo, private CompanyGuard $guard)
    {
    }

    #[Route('/api/companies/{companyId}/logo', name: 'api_company_logo_upload', methods: ['POST'], defaults: ['_api_respond' => true])]
    public function upload(Request $request, string $companyId): JsonResponse
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), CompanyProfileResource::WRITE_PERMISSION);

        $file = ReceivedFile::of($request);

        try {
            $attachment = $this->logo->set($company, $file->getClientOriginalName(), (string) file_get_contents($file->getPathname()), $this->guard->account()->getId());
        } catch (AttachmentRefused $refused) {
            throw DomainRule::refused('file', $refused->getMessage(), $refused->reason, $refused->params, $refused);
        }

        return new JsonResponse(['logoVersion' => $attachment->getFile()->getId()->toRfc4122()], Response::HTTP_CREATED);
    }

    #[Route('/api/companies/{companyId}/logo', name: 'api_company_logo_content', methods: ['GET'])]
    public function content(string $companyId): Response
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), CompanyProfileResource::READ_PERMISSION);

        $current = $this->logo->current($company);
        $contents = $this->logo->contentsOf($company);
        if (null === $current || null === $contents) {
            throw new NotFoundHttpException('This company has no logo.');
        }

        return new Response($contents, Response::HTTP_OK, [
            'Content-Type' => $current->getFile()->getMime(),
            'X-Content-Type-Options' => 'nosniff',
            // A picture is shown, never run: no script, no request, no form from it.
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; sandbox",
            // The screen asks for it by the version the profile names, so a changed logo is a new address.
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    #[Route('/api/companies/{companyId}/logo', name: 'api_company_logo_remove', methods: ['DELETE'])]
    public function remove(string $companyId): Response
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), CompanyProfileResource::WRITE_PERMISSION);

        $removed = $this->logo->remove($company, $this->guard->account()->getId());

        // What was taken off, so that « Annuler » puts this very picture back.
        return null === $removed
            ? new Response(status: Response::HTTP_NO_CONTENT)
            : new JsonResponse(['id' => $removed->getId()->toRfc4122(), 'name' => $removed->getFile()->getOriginalName()]);
    }

    /** Makes a logo taken off the logo again: what « Annuler » and « Récemment supprimés » send. */
    #[Route('/api/companies/{companyId}/logo/{attachmentId}/restore', name: 'api_company_logo_restore', methods: ['POST'], defaults: ['_api_respond' => true])]
    public function restore(string $companyId, string $attachmentId): JsonResponse
    {
        $ids = ['companyId' => $companyId, 'attachmentId' => $attachmentId];
        $company = $this->guard->companyForActing(CompanyPath::identifier($ids, 'companyId'), CompanyProfileResource::WRITE_PERMISSION);

        try {
            $restored = $this->logo->restore($company, CompanyPath::identifier($ids, 'attachmentId'), $this->guard->account()->getId());
        } catch (AttachmentRefused $refused) {
            // Said on the whole request: a restore sends no file.
            throw DomainRule::refused(DomainRule::WHOLE_REQUEST, $refused->getMessage(), $refused->reason, $refused->params, $refused);
        }
        if (null === $restored) {
            throw new NotFoundHttpException('This company never had that logo.');
        }

        return new JsonResponse(['logoVersion' => $restored->getFile()->getId()->toRfc4122()]);
    }
}
