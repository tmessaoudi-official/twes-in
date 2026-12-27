<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Infrastructure\Settings;

use App\Fiscal\Application\Basis\TaxBasisSettings;
use App\Fiscal\Application\Choices\FiscalChoices;
use App\Fiscal\Application\Corrections\StampOnCorrectionSettings;
use App\Fiscal\Application\Rounding\VatRoundingSettings;
use App\Fiscal\Domain\Calculation\RoundingPoint;
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Fiscal\Domain\ValueObject\StampOnCorrection;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Tenancy\Domain\Model\Company;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The company's fiscal choices from its settings, each read once a request and forgotten when the worker moves to the
 * next, which may follow a change.
 */
final class RememberedFiscalChoices implements FiscalChoices, ResetInterface
{
    /** @var array<string, string> by setting key and company id */
    private array $read = [];

    public function __construct(private readonly ReadSetting $settings)
    {
    }

    public function vatRoundingPoint(Company $company): RoundingPoint
    {
        return RoundingPoint::from($this->text($company, VatRoundingSettings::POINT));
    }

    public function taxBasis(Company $company): TaxBasis
    {
        return TaxBasis::from($this->text($company, TaxBasisSettings::BASIS));
    }

    public function stampOnCorrection(Company $company): StampOnCorrection
    {
        return StampOnCorrection::from($this->text($company, StampOnCorrectionSettings::STAMP));
    }

    public function reset(): void
    {
        $this->read = [];
    }

    private function text(Company $company, string $key): string
    {
        return $this->read[$key.' '.$company->getId()->toRfc4122()] ??= $this->settings->text(new SettingContext($company), $key);
    }
}
