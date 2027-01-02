<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Application\Discount\LineDiscountEntrySettings;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Model\Unit;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Invoices\Infrastructure\ApiPlatform\Resource\InvoiceOptionsResource;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\InvoicePermission;
use App\Settings\Application\ReadSetting;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;

/** @implements ProviderInterface<InvoiceOptionsResource> */
final readonly class InvoiceOptionsProvider implements ProviderInterface
{
    public function __construct(
        private CompanyGuard $guard,
        private EstablishmentRepository $establishments,
        private UnitRepository $units,
        private TaxComponentRepository $taxes,
        private CurrencyScales $scales,
        private FiscalPresets $presets,
        private ReadSetting $settings,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): InvoiceOptionsResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), InvoicePermission::READ);
        $companyId = $company->getId();
        $decimal = static fn (?string $value): ?string => null === $value ? null : Decimal::format(Decimal::of($value), 3);

        $options = new InvoiceOptionsResource();
        $options->currency = $company->getCurrency();
        $options->currencyScale = $this->scales->of($company->getCurrency());
        $options->establishments = \array_map(static fn (Establishment $establishment): array => [
            'id' => $establishment->getId()->toRfc4122(),
            'code' => $establishment->getCode(),
            'name' => $establishment->getName(),
            'isDefault' => $establishment->isDefault(),
            'isActive' => $establishment->isActive(),
        ], $this->establishments->ofCompany($companyId));
        $asUnit = static fn (Unit $unit): array => [
            'id' => $unit->getId()->toRfc4122(),
            'code' => $unit->getCode(),
            'name' => $unit->getName(),
            'decimals' => $unit->getDecimals(),
        ];
        $units = $this->units->ofCompany($companyId);
        $options->units = array_values(\array_map($asUnit, array_filter($units, static fn (Unit $unit): bool => $unit->isActive())));
        $options->retiredUnits = array_values(\array_map($asUnit, array_filter($units, static fn (Unit $unit): bool => !$unit->isActive())));
        $asTax = static fn (TaxComponent $tax): array => [
            'id' => $tax->getId()->toRfc4122(),
            'code' => $tax->getCode(),
            'name' => $tax->getName(),
            'kind' => $tax->getKind()->value,
            'family' => $tax->getFamily()->value,
            'rate' => $decimal($tax->getRate()),
            'amount' => $decimal($tax->getAmount()),
            'threshold' => $decimal($tax->getThreshold()),
            'entersVatBase' => $tax->entersVatBase(),
            'isDefault' => $tax->isDefault(),
        ];
        $taxes = $this->taxes->ofCompany($companyId);
        $options->taxes = array_values(\array_map($asTax, array_filter($taxes, static fn (TaxComponent $tax): bool => $tax->isActive())));
        $options->retiredTaxes = array_values(\array_map($asTax, array_filter($taxes, static fn (TaxComponent $tax): bool => !$tax->isActive())));

        $options->operationCategory = $this->presets->get($company->getFiscalPreset())->invoiceFields->operationCategory;

        $options->lineDiscountAmountEntry = LineDiscountEntrySettings::entryOf($this->settings, $company);

        return $options;
    }
}
