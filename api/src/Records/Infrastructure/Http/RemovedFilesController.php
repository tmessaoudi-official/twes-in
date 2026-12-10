<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Infrastructure\Http;

use App\ModuleRegistry\Application\ModuleStates;
use App\Records\Application\RemovedFiles\DeclaresRemovedFiles;
use App\Records\Application\RemovedFiles\ReadRemovedFiles;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * « Récemment supprimés »'s files: those taken off records within the company's window, shown only to whoever may put each
 * back, under a module switched on. Putting one back is its record's own restore, at the address each names.
 */
#[AsController]
final readonly class RemovedFilesController
{
    /** Anyone who may read the company reaches the page, as its deletes; each file then asks its record's write permission. */
    private const string PERMISSION = 'company.read';

    public function __construct(private CompanyGuard $guard, private ModuleStates $modules, private ReadRemovedFiles $read)
    {
    }

    #[Route('/api/companies/{companyId}/removed-files', name: 'api_removed_file_list', methods: ['GET'])]
    public function list(string $companyId): Response
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), self::PERMISSION);
        $owners = array_values(array_filter(
            $this->read->owners(),
            fn (DeclaresRemovedFiles $owner): bool => $this->guard->may($company, $owner->permission()) && (null === $owner->module() || $this->modules->isEnabled($company->getId(), $owner->module())),
        ));

        return new JsonResponse(array_map(static fn (array $pending): array => [
            'id' => $pending['file']->id->toRfc4122(),
            'kind' => $pending['file']->kind,
            'name' => $pending['file']->name,
            'parentId' => $pending['file']->parentId->toRfc4122(),
            'parentLabel' => $pending['file']->parentLabel,
            'removedAt' => $pending['file']->removedAt->format(\DateTimeInterface::ATOM),
            'effectiveAt' => $pending['effectiveAt']->format(\DateTimeInterface::ATOM),
            'restorePath' => $pending['file']->restorePath,
        ], $this->read->pending($company, $owners)));
    }
}
