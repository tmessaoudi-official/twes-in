<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Application\TaxComponent\ManageTaxComponents;
use App\Fiscal\Application\TaxComponent\TaxComponentChanges;
use App\Fiscal\Application\TaxComponent\TaxComponentNotFound;
use App\Fiscal\Domain\Exception\InvalidFiscalValue;
use App\Fiscal\Infrastructure\ApiPlatform\Resource\TaxComponentResource;
use App\Fiscal\Infrastructure\ApiPlatform\Security\FiscalPermission;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProcessorInterface<TaxComponentResource, TaxComponentResource> */
final readonly class ReviseTaxComponentProcessor implements ProcessorInterface
{
    public function __construct(private ManageTaxComponents $manage, private CompanyGuard $guard, private FiscalPresets $presets)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): TaxComponentResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), FiscalPermission::WRITE);

        try {
            $component = $this->manage->revise(
                $company,
                CompanyPath::identifier($uriVariables, 'componentId'),
                new TaxComponentChanges($data->name, $data->rate, $data->amount, $data->threshold, $data->entersVatBase, $data->isDefault, $data->isActive, $data->exemptionMention, $data->sortOrder, $data->names, $data->salesAccount, $data->purchasesAccount),
                $this->guard->account()->getId(),
                $data->version,
            );
        } catch (TaxComponentNotFound $missing) {
            throw new NotFoundHttpException($missing->getMessage(), $missing);
        } catch (InvalidFiscalValue $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params, $refused);
        }

        return TaxComponentResource::of($component, $this->presets->get($company->getFiscalPreset())->invoiceFields);
    }
}
