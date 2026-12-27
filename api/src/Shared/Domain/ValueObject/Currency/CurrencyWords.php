<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Domain\ValueObject\Currency;

/**
 * What a currency is called when an amount is written out: per language, the nouns of its unit and of its smallest
 * part, in the forms that language counts with (AmountInWords::FORMS), and its decimals. A language it has no words in
 * says why, so a gap is a decision written down rather than a currency forgotten.
 */
final readonly class CurrencyWords
{
    /**
     * @param array<string, array{unit: list<string>, part: list<string>}> $nouns   per language
     * @param array<string, string>                                        $missing per language, why it has no words there
     */
    public function __construct(
        public string $currency,
        public int $digits,
        private array $nouns,
        private array $missing = [],
    ) {
    }

    /** @return array{unit: list<string>, part: list<string>}|null */
    public function in(string $language): ?array
    {
        return $this->nouns[$language] ?? null;
    }

    /** Why it has no words in this language, or null when it has some or nobody said. */
    public function missingIn(string $language): ?string
    {
        return $this->missing[$language] ?? null;
    }

    /** @return list<string> the languages it has words in */
    public function languages(): array
    {
        return array_keys($this->nouns);
    }
}
