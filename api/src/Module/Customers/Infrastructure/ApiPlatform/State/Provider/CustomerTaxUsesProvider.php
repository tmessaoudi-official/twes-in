<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Customers\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Fiscal\Application\TaxUse\RegimeChangeUses;
use App\Fiscal\Application\TaxUse\TaxUseCatalogue;
use App\Module\Customers\Domain\Repository\CustomerRepository;
use App\Module\Customers\Infrastructure\ApiPlatform\Resource\CustomerTaxUsesResource;
use App\Module\Customers\Infrastructure\ApiPlatform\Security\CustomerPermission;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * Asked by who may change a customer, before changing their regime: a customer the company does not have, or a regime
 * its preset does not offer, is no one's (404).
 *
 * @implements ProviderInterface<CustomerTaxUsesResource>
 */
final readonly class CustomerTaxUsesProvider implements ProviderInterface
{
    public function __construct(private CompanyGuard $guard, private CustomerRepository $customers, private RegimeChangeUses $regimes, private TaxUseCatalogue $catalogue)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): CustomerTaxUsesResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), CustomerPermission::WRITE);
        $id = $uriVariables['customerId'] ?? null;
        $code = $uriVariables['code'] ?? null;
        $customer = \is_string($id) && Uuid::isValid($id) ? $this->customers->ofIdInCompany(Uuid::fromString($id), $company->getId()) : null;
        $change = null !== $customer && \is_string($code) ? $this->regimes->ofCustomerRegime($company, $customer->getTaxRegime(), $code, $customer->getId()) : null;
        if (null === $change) {
            throw new NotFoundHttpException('No such customer or regime in this company.');
        }
        $may = fn (string $permission): bool => $this->guard->may($company, $permission);

        return CustomerTaxUsesResource::of($this->catalogue->counts($company, $change->refused, $may), $this->catalogue->counts($company, $change->lacking, $may));
    }
}
