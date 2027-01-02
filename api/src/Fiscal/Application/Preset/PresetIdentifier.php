<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Preset;

use App\Fiscal\Domain\ValueObject\IdentifierCheck;

/** A registration number a country's documents carry: the shape it has and, when its research sources one, its check. */
final readonly class PresetIdentifier
{
    /**
     * @param string                       $pattern           a regular expression the whole value matches, without delimiters
     * @param string                       $example           a number the pattern and the check accept, which a guide shows
     * @param list<string>                 $requiredFor       who must carry it: company, business_customer
     * @param array<string, string>        $foreignPatterns   the same number as other states issue it, by the prefix it starts
     *                                                        with: a customer or a supplier abroad holds its own country's, the
     *                                                        company never does; each pattern anchored at both ends
     * @param IdentifierParts|null         $parts             how it is read part by part, when the preset says, which `pattern`
     *                                                        is then made from
     * @param string|null                  $hintKey           a `fiscal` text a form shows under the field beside the example
     * @param list<PresetCheckAlternative> $checkAlternatives the second ways in beside `check`, each for the numbers
     *                                                        starting with its prefix
     */
    public function __construct(
        public string $key,
        public string $labelKey,
        public string $pattern,
        public string $example,
        public array $requiredFor,
        public ?IdentifierCheck $check = null,
        public array $foreignPatterns = [],
        public ?IdentifierParts $parts = null,
        public ?string $hintKey = null,
        public array $checkAlternatives = [],
    ) {
    }

    /** Whether a number of the right shape passes its check, or one of the second ways in beside it; with no check, it does. */
    public function accepts(string $value): bool
    {
        if (null === $this->check || $this->check->accepts($value)) {
            return true;
        }
        foreach ($this->checkAlternatives as $alternative) {
            if ($alternative->accepts($value)) {
                return true;
            }
        }

        return false;
    }

    /** @param string $holder one of the IdentifierRules holder constants, or '' for someone the preset requires nothing of */
    public function isRequiredOf(string $holder): bool
    {
        return '' !== $holder && \in_array($holder, $this->requiredFor, true);
    }

    /**
     * Another state's pattern when the value carries that state's prefix and its holder may hold one; null when the
     * preset's own pattern and check apply.
     *
     * @param string $holder one of the IdentifierRules holder constants, or ''
     */
    public function foreignPatternOf(string $value, string $holder): ?string
    {
        return IdentifierRules::COMPANY === $holder ? null : $this->foreignPatterns[substr($value, 0, 2)] ?? null;
    }

    /**
     * The one pattern a form checks a holder's value against before the API does: the preset's own, or any of the
     * states' a value may come from. The check digits stay the API's. None for a number read part by part: every way
     * of writing it is taken, and the API names the part that does not fit, which no pattern can say.
     *
     * @param string $holder one of the IdentifierRules holder constants, or ''
     */
    public function patternFor(string $holder): ?string
    {
        if (null !== $this->parts) {
            return null;
        }
        if (IdentifierRules::COMPANY === $holder || [] === $this->foreignPatterns) {
            return $this->pattern;
        }
        $bodies = \array_map(static fn (string $pattern): string => substr($pattern, 1, -1), [$this->pattern, ...array_values($this->foreignPatterns)]);

        return '^(?:'.implode('|', $bodies).')$';
    }
}
