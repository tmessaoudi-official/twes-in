<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Basis;

use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Settings\Application\Rules\OffersSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Domain\ValueObject\Refusal;

/**
 * A company types its prices tax included only where its country's preset allows it, and is asked only where the preset
 * leaves it a choice.
 */
final readonly class TaxBasisAllowed implements OffersSetting
{
    public const string NOT_IN_PRESET = 'tax_basis_not_in_preset';

    public function __construct(private FiscalPresets $presets)
    {
    }

    public function key(): string
    {
        return TaxBasisSettings::BASIS;
    }

    public function offered(SettingContext $context): bool
    {
        return null === $context->company || \count($this->presets->get($context->company->getFiscalPreset())->taxBases) > 1;
    }

    public function refusal(mixed $value, SettingContext $context): ?Refusal
    {
        $basis = \is_string($value) ? TaxBasis::tryFrom($value) : null;
        if (null === $basis || null === $context->company) {
            return null;
        }
        $country = $context->company->getFiscalPreset();

        return \in_array($basis, $this->presets->get($country)->taxBases, true) ? null : self::notInPreset($country);
    }

    public function refusals(): array
    {
        return [self::notInPreset('TN')];
    }

    public function changed(mixed $value): void
    {
    }

    private static function notInPreset(string $country): Refusal
    {
        return new Refusal(self::NOT_IN_PRESET, \sprintf('the %s preset does not allow prices typed on this basis', $country));
    }
}
