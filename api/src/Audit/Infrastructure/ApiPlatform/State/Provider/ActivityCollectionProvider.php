<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Audit\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use App\Audit\Application\ActivityEntry;
use App\Audit\Application\ReadActivity;
use App\Audit\Infrastructure\ApiPlatform\Payload\ActivitySearchReader;
use App\Audit\Infrastructure\ApiPlatform\Resource\ActivityResource;
use App\Audit\Infrastructure\ApiPlatform\Security\AuditPermission;
use App\Shared\Infrastructure\ApiPlatform\Payload\Paging;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One page of the company's journal. A sign-in address is a person's whereabouts, so it is left out for a reader who
 * does not hold `audit.address.read`: the owner and the admin by default, and any role the company gives it to.
 *
 * @implements ProviderInterface<ActivityResource>
 */
final readonly class ActivityCollectionProvider implements ProviderInterface
{
    public function __construct(private ReadActivity $read, private CompanyGuard $guard, private Paging $paging, private TranslatorInterface $translator)
    {
    }

    /** @return TraversablePaginator<ActivityResource> */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), AuditPermission::READ);
        $search = ActivitySearchReader::read(Paging::parameters($context), Paging::text($operation), $company, $this->translator->getLocale());
        $withAddress = $this->guard->may($company, AuditPermission::ADDRESS_READ);

        return $this->paging->paginator(
            $this->read->search($company, $search, $this->paging->request($operation, $context)),
            static fn (ActivityEntry $entry): ActivityResource => ActivityResource::of($entry, $withAddress),
        );
    }
}
