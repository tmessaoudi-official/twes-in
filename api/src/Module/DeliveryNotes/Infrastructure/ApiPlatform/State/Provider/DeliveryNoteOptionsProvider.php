<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Model\Unit;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Fiscal\Domain\ValueObject\TaxKind;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\Resource\DeliveryNoteOptionsResource;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\Security\DeliveryNotePermission;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;

/** @implements ProviderInterface<DeliveryNoteOptionsResource> */
final readonly class DeliveryNoteOptionsProvider implements ProviderInterface
{
    public function __construct(
        private CompanyGuard $guard,
        private EstablishmentRepository $establishments,
        private UnitRepository $units,
        private TaxComponentRepository $taxes,
        private CurrencyScales $scales,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): DeliveryNoteOptionsResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), DeliveryNotePermission::READ);
        $companyId = $company->getId();

        $options = new DeliveryNoteOptionsResource();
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
            'family' => $tax->getFamily()->value,
            'rate' => Decimal::format(Decimal::of($tax->getRate() ?? '0'), 3),
            'entersVatBase' => $tax->entersVatBase(),
            'isDefault' => $tax->isLineDefault(),
        ];
        $taxes = array_filter($this->taxes->ofCompany($companyId), static fn (TaxComponent $tax): bool => TaxKind::PercentageLine === $tax->getKind());
        $options->taxes = array_values(\array_map($asTax, array_filter($taxes, static fn (TaxComponent $tax): bool => $tax->isActive())));
        $options->retiredTaxes = array_values(\array_map($asTax, array_filter($taxes, static fn (TaxComponent $tax): bool => !$tax->isActive())));

        return $options;
    }
}
