<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Domain\ValueObject;

use App\Shared\Domain\Service\TypedText;
use App\Tenancy\Domain\Exception\InvalidNumbering;

/**
 * How a document number is written: literal text around the tokens `{YYYY}`, `{YY}`, `{MM}`, `{EST}` (the issuing
 * establishment's code, which keeps the numbers of two establishments apart) and exactly one sequence, `{SEQ}` or `{SEQ:n}` padded with zeros to n digits (1 to 12) and never cut when it grows wider. The
 * literal text is letters, digits, spaces and `_ . / -`, because a number is printed, typed back by customers and
 * carried in e-invoice identifiers.
 */
final readonly class NumberFormat
{
    public const int MAX_LENGTH = 64;
    public const int MAX_PADDING = 12;

    /** How many digits the widest sequence a series counts to has (`NumberingSeries::NEXT_NUMBER_MAX`). */
    private const int SEQUENCE_DIGITS = 10;

    private const string TOKEN = '/(\{[^{}]*\})/';
    private const string LITERAL = '#^[A-Za-z0-9 _./-]*\z#';

    public string $pattern;

    /** @throws InvalidNumbering */
    public function __construct(string $pattern)
    {
        $pattern = TypedText::trimmed($pattern);
        if ('' === $pattern) {
            throw new InvalidNumbering('format', 'A numbering format cannot be blank.', 'value_required');
        }
        if (\strlen($pattern) > self::MAX_LENGTH) {
            throw new InvalidNumbering('format', \sprintf('A numbering format holds at most %d characters.', self::MAX_LENGTH), 'invalid_text', ['max' => self::MAX_LENGTH]);
        }

        $sequences = 0;
        foreach (self::parts($pattern) as $part) {
            if (!str_starts_with($part, '{')) {
                if (1 !== preg_match(self::LITERAL, $part)) {
                    throw new InvalidNumbering('format', \sprintf('"%s" may only carry letters, digits, spaces, "_", ".", "/" and "-" around its tokens.', $pattern), 'numbering_format', ['max' => self::MAX_PADDING]);
                }
                continue;
            }
            $token = substr($part, 1, -1);
            if (\in_array($token, ['YYYY', 'YY', 'MM', 'EST'], true)) {
                continue;
            }
            if (1 !== preg_match('/^SEQ(?::([0-9]{1,2}))?\z/', $token, $match)) {
                throw new InvalidNumbering('format', \sprintf('"%s" is not a numbering token: use {YYYY}, {YY}, {MM}, {EST}, {SEQ} or {SEQ:n}.', $part), 'numbering_format', ['max' => self::MAX_PADDING]);
            }
            $padding = isset($match[1]) ? (int) $match[1] : 1;
            if ($padding < 1 || $padding > self::MAX_PADDING) {
                throw new InvalidNumbering('format', \sprintf('A sequence is padded to 1 to %d digits.', self::MAX_PADDING), 'numbering_format', ['max' => self::MAX_PADDING]);
            }
            ++$sequences;
        }
        if (1 !== $sequences) {
            throw new InvalidNumbering('format', 'A numbering format carries exactly one sequence, {SEQ} or {SEQ:n}.', 'numbering_format', ['max' => self::MAX_PADDING]);
        }

        $this->pattern = $pattern;
    }

    /** Whether a number printed with this format names its year, `{YYYY}` or `{YY}`. */
    public function printsYear(): bool
    {
        return [] !== array_intersect(['{YYYY}', '{YY}'], self::parts($this->pattern));
    }

    /** Whether a number printed with this format names its month, `{MM}`. */
    public function printsMonth(): bool
    {
        return \in_array('{MM}', self::parts($this->pattern), true);
    }

    public function render(int $number, \DateTimeImmutable $date, string $establishmentCode): string
    {
        $out = '';
        foreach (self::parts($this->pattern) as $part) {
            $out .= match (true) {
                '{YYYY}' === $part => $date->format('Y'),
                '{YY}' === $part => $date->format('y'),
                '{MM}' === $part => $date->format('m'),
                '{EST}' === $part => $establishmentCode,
                str_starts_with($part, '{SEQ') => str_pad((string) $number, '{SEQ}' === $part ? 1 : (int) substr($part, 5, -1), '0', \STR_PAD_LEFT),
                default => $part,
            };
        }

        return $out;
    }

    /** How the numbers it prints on that day read, around their sequence. */
    public function printedOn(\DateTimeImmutable $date, string $establishmentCode): PrintedSequence
    {
        $sequence = array_find(self::parts($this->pattern), static fn (string $part): bool => str_starts_with($part, '{SEQ')) ?? throw new \LogicException('A format carries a sequence.');
        [$before, $after] = explode($sequence, $this->pattern, 2);
        $printed = static fn (string $around): string => strtr($around, ['{YYYY}' => $date->format('Y'), '{YY}' => $date->format('y'), '{MM}' => $date->format('m'), '{EST}' => $establishmentCode]);

        return new PrintedSequence($printed($before), '{SEQ}' === $sequence ? 1 : (int) substr($sequence, 5, -1), $printed($after));
    }

    /**
     * That day, then a day of each later period whose numbers documents may carry already: a month printed without its
     * year comes round, its numbers with it, so every month of the year; a year printed never does, so its periods up to
     * the furthest one a document was numbered in, which a clock run ahead puts past the day.
     *
     * @return non-empty-list<\DateTimeImmutable>
     */
    public function daysPrintedAgain(\DateTimeImmutable $day, ?\DateTimeImmutable $furthest = null): array
    {
        $days = [$day];
        // From the month's first day: a month added to a 31st would skip the next one.
        $first = $day->modify('first day of this month');
        if (!$this->printsYear()) {
            return $this->printsMonth() ? [$day, ...\array_map(static fn (int $months): \DateTimeImmutable => $first->modify("+$months months"), range(1, 11))] : $days;
        }
        [$next, $step] = $this->printsMonth() ? [$first->modify('+1 month'), '+1 month'] : [$first->modify('first day of january next year'), '+1 year'];
        for ($until = $furthest?->format('Y-m') ?? ''; $next->format('Y-m') <= $until; $next = $next->modify($step)) {
            $days[] = $next;
        }

        return $days;
    }

    /**
     * How many characters a number of this format can come to for an establishment coded `$code`, its sequence as wide as
     * a series counts: a number is kept on its document in as many characters as a format is written in, so one that
     * could outgrow them is refused while the format is typed, never on the day a document is issued.
     */
    public function longestFor(string $establishmentCode): int
    {
        $length = 0;
        foreach (self::parts($this->pattern) as $part) {
            $length += match (true) {
                '{YYYY}' === $part => 4,
                '{YY}' === $part, '{MM}' === $part => 2,
                '{EST}' === $part => \strlen($establishmentCode),
                '{SEQ}' === $part => self::SEQUENCE_DIGITS,
                str_starts_with($part, '{SEQ:') => max((int) substr($part, 5, -1), self::SEQUENCE_DIGITS),
                default => \strlen($part),
            };
        }

        return $length;
    }

    /**
     * Whether a number this format prints for an establishment coded `$code` could be one `$other` prints for one coded
     * `$otherCode`, whatever the sequences and days come to: two series of one document type must never share one. Both
     * are walked together a character at a time, each a row of characters and runs of digits, one place in each at a
     * time: the pairs of places are few, where the sets of places each could be in double with every digit. A month is
     * taken as any two digits and a sequence as any digits from its padding on, so a pair kept apart by that difference
     * alone is taken as sharing: a refusal to spare, never a collision let through.
     */
    public function mayPrintAsOf(self $other, string $code, string $otherCode): bool
    {
        $one = self::shape($this->pattern, $code);
        $two = self::shape($other->pattern, $otherCode);
        $alphabet = array_unique([...str_split('0123456789'), ...array_filter(array_column([...$one, ...$two], 0), \is_string(...))]);
        $pending = [[[0, 0], [0, 0]]];
        $seen = [];
        while ([] !== $pending) {
            [$here, $there] = array_pop($pending);
            $key = implode(':', [...$here, ...$there]);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            if ($here === [\count($one), 0] && $there === [\count($two), 0]) {
                return true;
            }
            // A run read to its least may be left with nothing more read, in either.
            if (self::mayLeave($one, $here)) {
                $pending[] = [[$here[0] + 1, 0], $there];
            }
            if (self::mayLeave($two, $there)) {
                $pending[] = [$here, [$there[0] + 1, 0]];
            }
            foreach ($alphabet as $char) {
                $onward = self::step($one, $here, (string) $char);
                $along = self::step($two, $there, (string) $char);
                if (null !== $onward && null !== $along) {
                    $pending[] = [$onward, $along];
                }
            }
        }

        return false;
    }

    /**
     * A format as the characters it prints: each a character it must be, or null for a digit, with how many times at
     * least and at most (no bound for a sequence).
     *
     * @return list<array{string|null, int, int}>
     */
    private static function shape(string $pattern, string $code): array
    {
        $shape = [];
        foreach (self::parts($pattern) as $part) {
            $digits = match (true) {
                '{YYYY}' === $part => [4, 4],
                '{YY}' === $part, '{MM}' === $part => [2, 2],
                '{SEQ}' === $part => [1, \PHP_INT_MAX],
                str_starts_with($part, '{SEQ:') => [(int) substr($part, 5, -1), \PHP_INT_MAX],
                default => null,
            };
            if (null !== $digits) {
                $shape[] = [null, ...$digits];
                continue;
            }
            foreach (str_split('{EST}' === $part ? $code : $part) as $char) {
                $shape[] = [$char, 1, 1];
            }
        }

        return $shape;
    }

    /**
     * Where a walk standing at `$place` goes on to by reading `$char`: past a character, or one digit further into a run,
     * counted up to its least only when it has no bound, so the walk stays finite. Null where it cannot read it.
     *
     * @param list<array{string|null, int, int}> $shape
     * @param array{int, int}                    $place
     *
     * @return array{int, int}|null
     */
    private static function step(array $shape, array $place, string $char): ?array
    {
        [$at, $read] = $place;
        if (!isset($shape[$at])) {
            return null;
        }
        [$wanted, $least, $most] = $shape[$at];
        if (null !== $wanted) {
            return $char === $wanted ? [$at + 1, 0] : null;
        }
        if (!ctype_digit($char) || $read >= $most) {
            return null;
        }

        return [$at, \PHP_INT_MAX === $most ? min($read + 1, $least) : $read + 1];
    }

    /**
     * Whether a walk stands in a run of digits it has read to its least.
     *
     * @param list<array{string|null, int, int}> $shape
     * @param array{int, int}                    $place
     */
    private static function mayLeave(array $shape, array $place): bool
    {
        [$at, $read] = $place;

        return isset($shape[$at]) && null === $shape[$at][0] && $read >= $shape[$at][1];
    }

    /** @return list<string> literal runs and `{…}` tokens, in order */
    private static function parts(string $pattern): array
    {
        return array_values(array_filter(
            preg_split(self::TOKEN, $pattern, -1, \PREG_SPLIT_DELIM_CAPTURE) ?: [],
            static fn (string $part): bool => '' !== $part,
        ));
    }
}
