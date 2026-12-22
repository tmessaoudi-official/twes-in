<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Preset;

/**
 * One part of a registration number: its name, which a refusal says and the screens word, the pattern it has, and what
 * a letter that does not fit it does. A letter part may be kept and marked « À vérifier » where the preset says so
 * (docs/SPEC.md § 7, 2026-11-18 11:25, B75): its letters are a set the sources list, which a newer one may widen; a
 * digit part never is, its count and digits being the number itself.
 */
final readonly class IdentifierPart
{
    /** A part that does not fit refuses the number: today's answer and the default. */
    public const string REFUSE = 'refuse';
    /** A single letter outside the part's set is kept, the number stored and marked « À vérifier ». */
    public const string MARK = 'mark';

    /** What any one letter part reads, whatever its own set: one capital letter. */
    private const string ANY_LETTER = '[A-Z]';

    /**
     * @param string $pattern    a regular expression the part matches whole, without delimiters or anchors
     * @param string $onMismatch self::REFUSE, or self::MARK for a part matching one capital letter and nothing else
     */
    public function __construct(
        public string $name,
        public string $pattern,
        public string $onMismatch = self::REFUSE,
    ) {
    }

    /** The pattern the part is read by: its own, or any one capital letter for a part kept when it does not fit. */
    public function readPattern(): string
    {
        return self::MARK === $this->onMismatch ? self::ANY_LETTER : $this->pattern;
    }

    /** Whether what was read of the part fits its own pattern. */
    public function fits(string $value): bool
    {
        return 1 === preg_match('#^(?:'.$this->pattern.')$#uD', $value);
    }

    /**
     * Whether a part may be kept when it does not fit: its pattern matches one capital letter and nothing else, no digit,
     * no small letter, no two letters, no empty text, so keeping it never lets a digit or a longer piece through.
     */
    public static function isOneLetter(string $pattern): bool
    {
        $matches = static fn (string $text): bool => 1 === preg_match('#^(?:'.$pattern.')$#uD', $text);
        $letters = array_filter(range('A', 'Z'), $matches);
        foreach ([...range('0', '9'), ...range('a', 'z'), '', 'AA', 'A0', '0A', '-', '/'] as $other) {
            if ($matches((string) $other)) {
                return false;
            }
        }

        return [] !== $letters;
    }
}
