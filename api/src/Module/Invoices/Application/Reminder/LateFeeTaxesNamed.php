<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application\Reminder;

use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\ValueObject\TaxKind;
use App\Settings\Application\Rules\GovernsSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Domain\ValueObject\Refusal;

/**
 * The taxes a late fee's line carries are the company's own line taxes, each named once, so no fee is drafted later on
 * what the save let through: a code the company has no tax under, a tax it retired, or one charged on the whole document
 * (the stamp, a withholding) rather than on a line is refused, naming the code. A tax retired after it was named is the
 * drafting's to say (`DraftLateFee`). Nothing follows a change but the fees drafted afterwards.
 */
final readonly class LateFeeTaxesNamed implements GovernsSetting
{
    public const string UNKNOWN = 'unknown_late_fee_tax';
    public const string RETIRED = 'late_fee_tax_retired';
    public const string NOT_ON_LINES = 'late_fee_tax_not_on_lines';
    public const string TWICE = 'late_fee_tax_twice';

    public function __construct(private TaxComponentRepository $taxes)
    {
    }

    public function key(): string
    {
        return LateFeeSettings::LINE_TAXES;
    }

    public function refusal(mixed $value, SettingContext $context): ?Refusal
    {
        // count: the company's own taxes, each named once: the first unknown or repeated one is refused
        if (!\is_array($value) || !array_is_list($value)) {
            return self::refused(self::UNKNOWN, '');
        }
        $named = [];
        foreach ($value as $code) {
            if (!\is_string($code)) {
                return self::refused(self::UNKNOWN, \is_scalar($code) ? (string) $code : '');
            }
            if (\in_array($code, $named, true)) {
                return self::refused(self::TWICE, $code);
            }
            $named[] = $code;
            $tax = null === $context->company ? null : $this->taxes->ofCodeInCompany($code, $context->company->getId());
            if (null === $tax) {
                return self::refused(self::UNKNOWN, $code);
            }
            if (!$tax->isActive()) {
                return self::refused(self::RETIRED, $code);
            }
            if (TaxKind::PercentageLine !== $tax->getKind()) {
                return self::refused(self::NOT_ON_LINES, $code);
            }
        }

        return null;
    }

    public function refusals(): array
    {
        return [self::refused(self::UNKNOWN, 'TVA19'), self::refused(self::RETIRED, 'TVA19'), self::refused(self::NOT_ON_LINES, 'TIMBRE'), self::refused(self::TWICE, 'TVA19')];
    }

    public function changed(mixed $value): void
    {
    }

    private static function refused(string $reason, string $code): Refusal
    {
        return new Refusal($reason, \sprintf('%s: %s', $reason, $code), ['tax' => $code]);
    }
}
