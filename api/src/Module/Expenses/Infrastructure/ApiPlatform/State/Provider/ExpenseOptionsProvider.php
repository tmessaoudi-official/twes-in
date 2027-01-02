<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\ValueObject\TaxKind;
use App\Module\Expenses\Domain\Repository\ExpenseCategoryRepository;
use App\Module\Expenses\Domain\ValueObject\TejOperationCode;
use App\Module\Expenses\Infrastructure\ApiPlatform\Resource\ExpenseOptionsResource;
use App\Module\Expenses\Infrastructure\ApiPlatform\Resource\ExpenseResource;
use App\Module\Expenses\Infrastructure\ApiPlatform\Security\ExpensePermission;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;

/** @implements ProviderInterface<ExpenseOptionsResource> */
final readonly class ExpenseOptionsProvider implements ProviderInterface
{
    public function __construct(
        private CompanyGuard $guard,
        private CurrencyScales $scales,
        private ExpenseCategoryRepository $categories,
        private TaxComponentRepository $taxes,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ExpenseOptionsResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), ExpensePermission::READ);

        $options = new ExpenseOptionsResource();
        $options->currency = $company->getCurrency();
        $options->currencyScale = $this->scales->of($company->getCurrency());
        foreach ($this->categories->ofCompany($company->getId()) as $category) {
            if ($category->isActive()) {
                $options->categories[] = ['id' => $category->getId()->toRfc4122(), 'name' => $category->getName(), 'parentId' => $category->getParent()?->getId()->toRfc4122()];
            }
        }
        foreach ($this->taxes->ofCompany($company->getId()) as $tax) {
            if ($tax->isActive() && TaxKind::PercentageLine === $tax->getKind()) {
                $options->taxes[] = ['id' => $tax->getId()->toRfc4122(), 'code' => $tax->getCode(), 'name' => $tax->getName(), 'rate' => (string) $tax->getRate(), 'entersVatBase' => $tax->entersVatBase()];
            }
            if ($tax->isActive() && TaxKind::FixedDocument === $tax->getKind()) {
                $options->charges[] = ['id' => $tax->getId()->toRfc4122(), 'code' => $tax->getCode(), 'name' => $tax->getName(), 'amount' => Decimal::format(Decimal::of($tax->getAmount() ?? '0'), $options->currencyScale)];
            }
            $rate = $tax->getRate();
            if ($tax->isActive() && TaxKind::WithholdingTotal === $tax->getKind() && null !== $rate) {
                $threshold = $tax->getThreshold();
                $options->withholdings[] = [
                    'code' => $tax->getCode(),
                    'name' => $tax->getName(),
                    'rate' => Decimal::format(Decimal::of($rate), 3),
                    'threshold' => null === $threshold ? null : Decimal::format(Decimal::of($threshold), $options->currencyScale),
                ];
            }
        }
        $options->paymentMethods = ExpenseResource::methods();
        if (TejOperationCode::PRESET === $company->getFiscalPreset()) {
            $options->withholdingOperationCodes = \array_map(static fn (TejOperationCode $code): array => ['code' => $code->value, 'label' => $code->label()], TejOperationCode::cases());
        }

        return $options;
    }
}
