<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Settings\Application\Rules;

use App\Settings\Application\SettingContext;
use App\Shared\Application\Intl\CurrencyWordsCatalogue;
use App\Shared\Domain\ValueObject\Refusal;

/**
 * A company asks for its totals in words only in a currency that has some: switched on in another, the setting would
 * promise a line no document prints. A currency worded in some languages only is taken, its documents in the others
 * going without, as the setting's hint says. Turning it off is always taken.
 */
final readonly class AmountInWordsHasNouns implements GovernsSetting
{
    public const string NO_WORDS = 'currency_without_words';

    public function __construct(private CurrencyWordsCatalogue $words)
    {
    }

    public function key(): string
    {
        return 'document.amount_in_words';
    }

    public function refusal(mixed $value, SettingContext $context): ?Refusal
    {
        $currency = $context->company?->getCurrency();

        return true !== $value || null === $currency || null !== $this->words->of($currency) ? null : $this->noWords($currency);
    }

    public function refusals(): array
    {
        return [$this->noWords('JPY')];
    }

    public function changed(mixed $value): void
    {
    }

    private function noWords(string $currency): Refusal
    {
        $worded = implode(', ', $this->words->currencies());

        return new Refusal(self::NO_WORDS, \sprintf('%s has no words to write an amount out in; these have: %s', $currency, $worded), ['currency' => $currency, 'currencies' => $worded]);
    }
}
