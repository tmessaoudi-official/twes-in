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
use App\Fiscal\Application\TaxComponent\TaxComponentCodeTaken;
use App\Fiscal\Application\TaxComponent\TaxComponentDraft;
use App\Fiscal\Domain\Exception\InvalidFiscalValue;
use App\Fiscal\Infrastructure\ApiPlatform\Resource\TaxComponentResource;
use App\Fiscal\Infrastructure\ApiPlatform\Security\FiscalPermission;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;

/** @implements ProcessorInterface<TaxComponentResource, TaxComponentResource> */
final readonly class CreateTaxComponentProcessor implements ProcessorInterface
{
    public function __construct(private ManageTaxComponents $manage, private CompanyGuard $guard, private FiscalPresets $presets)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): TaxComponentResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), FiscalPermission::WRITE);

        try {
            $component = $this->manage->create(
                $company,
                new TaxComponentDraft($data->code, $data->name, $data->family, $data->rate, $data->amount, $data->threshold, $data->entersVatBase, $data->isDefault, $data->exemptionMention, $data->sortOrder, $data->names ?? [], $data->salesAccount, $data->purchasesAccount),
                $this->guard->account()->getId(),
            );
        } catch (TaxComponentCodeTaken $taken) {
            throw DomainRule::conflict('code', $taken->getMessage(), 'tax_code_taken', [], $taken);
        } catch (InvalidFiscalValue $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params, $refused);
        }

        return TaxComponentResource::of($component, $this->presets->get($company->getFiscalPreset())->invoiceFields);
    }
}
