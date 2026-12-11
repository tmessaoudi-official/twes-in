<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Fiscal\Application\TaxUse\RegimeChangeUses;
use App\Fiscal\Application\TaxUse\TaxUseCatalogue;
use App\Fiscal\Application\TaxUse\TaxUses;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Infrastructure\ApiPlatform\Resource\TaxUsesResource;
use App\Fiscal\Infrastructure\ApiPlatform\Security\FiscalPermission;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Resource\CompanyProfileResource;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * A tax is asked by who may change the company's taxes, a VAT regime by who may change its profile: a tax the company
 * does not have, or a regime its preset does not offer, is no one's (404).
 *
 * @implements ProviderInterface<TaxUsesResource>
 */
final readonly class TaxUsesProvider implements ProviderInterface
{
    public function __construct(private CompanyGuard $guard, private TaxUseCatalogue $catalogue, private TaxComponentRepository $taxes, private RegimeChangeUses $regimes)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TaxUsesResource
    {
        $companyId = CompanyPath::identifier($uriVariables, 'companyId');
        if (TaxUsesResource::OF_VAT_REGIME === $operation->getName()) {
            $company = $this->guard->companyForActing($companyId, CompanyProfileResource::WRITE_PERMISSION);
            $code = $uriVariables['code'] ?? null;
            $change = \is_string($code) ? $this->regimes->ofCompanyRegime($company, $code) : null;
            if (null === $change) {
                throw new NotFoundHttpException('No such tax or regime in this company.');
            }
            $may = fn (string $permission): bool => $this->guard->may($company, $permission);

            return TaxUsesResource::of($this->catalogue->counts($company, $change->refused, $may), $this->catalogue->counts($company, $change->lacking, $may));
        }
        $company = $this->guard->companyForActing($companyId, FiscalPermission::WRITE);
        $id = $uriVariables['componentId'] ?? null;
        $tax = \is_string($id) && Uuid::isValid($id) ? $this->taxes->ofIdInCompany(Uuid::fromString($id), $company->getId()) : null;
        if (null === $tax) {
            throw new NotFoundHttpException('No such tax or regime in this company.');
        }

        return TaxUsesResource::of($this->catalogue->counts($company, TaxUses::ofComponent($tax->getId()), fn (string $permission): bool => $this->guard->may($company, $permission)));
    }
}
