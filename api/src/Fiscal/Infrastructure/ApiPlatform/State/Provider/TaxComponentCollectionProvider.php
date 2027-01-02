<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Application\TaxComponent\ManageTaxComponents;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Infrastructure\ApiPlatform\Resource\TaxComponentResource;
use App\Fiscal\Infrastructure\ApiPlatform\Security\FiscalPermission;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;

/** @implements ProviderInterface<TaxComponentResource> */
final readonly class TaxComponentCollectionProvider implements ProviderInterface
{
    public function __construct(private ManageTaxComponents $manage, private CompanyGuard $guard, private FiscalPresets $presets)
    {
    }

    /** @return list<TaxComponentResource> */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), FiscalPermission::READ);

        $printed = $this->presets->get($company->getFiscalPreset())->invoiceFields;

        return \array_map(static fn (TaxComponent $component) => TaxComponentResource::of($component, $printed), $this->manage->list($company));
    }
}
