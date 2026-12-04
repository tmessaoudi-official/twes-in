<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Preset;

use App\Shared\Domain\ValueObject\CheckMark;

/**
 * A number kept with a letter outside its part's set, where the preset answers « mark » for that part (docs/SPEC.md
 * § 7, 2026-11-18 11:25, B75), marks the record that carries it « À vérifier », one line per number after the note the
 * mark already carries, as a phone kept outside its country's ranges does. Only a number that changed is judged: the
 * same number sent back leaves a mark someone took off as it is, and adds no second line.
 */
final readonly class DoubtedNumbers
{
    public function __construct(private DoubtedNumberWords $words)
    {
    }

    /**
     * @param array<string, string> $values the numbers sent, in their stored form
     * @param array<string, string> $held   the numbers the record holds; empty for a new one
     * @param string                $holder one of `IdentifierRules`' holder constants, or ''
     * @param CheckMark|null        $mark   the mark as written, else as the record holds it
     *
     * @return CheckMark|null the mark with a line for each number changed and doubted; null when none is
     */
    public function markOn(FiscalPreset $preset, array $values, array $held, string $holder, ?CheckMark $mark): ?CheckMark
    {
        $lines = [];
        $changed = self::changed($preset, $values, $held, $holder);
        foreach ($preset->identifiers as $identifier) {
            if (isset($changed[$identifier->key])) {
                $lines[] = $this->words->line($identifier, $values[$identifier->key], $changed[$identifier->key]);
            }
        }
        if ([] === $lines) {
            return null;
        }
        $before = true === $mark?->marked ? $mark->note : null;
        $note = implode("\n", null === $before || '' === $before ? $lines : [$before, ...$lines]);

        return new CheckMark(true, mb_substr($note, 0, CheckMark::NOTE_MAX));
    }

    /**
     * The numbers a save would mark: each changed from what the record holds and doubted, with its parts doubted; an
     * import reads it before writing, to say on its cell what the save does with it.
     *
     * @param array<string, string> $values the numbers sent, in their stored form
     * @param array<string, string> $held   the numbers the record holds; empty for a new one
     * @param string                $holder one of `IdentifierRules`' holder constants, or ''
     *
     * @return array<string, list<string>> by identifier key, in the preset's order
     */
    public static function changed(FiscalPreset $preset, array $values, array $held, string $holder): array
    {
        $changed = [];
        foreach (IdentifierRules::doubts($preset, $values, $holder) as $key => $parts) {
            if (($held[$key] ?? null) !== ($values[$key] ?? null)) {
                $changed[$key] = $parts;
            }
        }

        return $changed;
    }
}
