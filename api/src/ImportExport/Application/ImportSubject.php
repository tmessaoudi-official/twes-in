<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application;

/**
 * What one kind of thing looks like when it is imported: customers, products, then vendors and opening stock
 * (docs/SPEC.md § 7, 2026-09-17).
 *
 * A subject is built FOR a company, never once for the application, because two of its columns are the company's own:
 * the registration numbers its fiscal preset asks for, and the custom fields it has defined. A template shared by
 * every company would either omit them or invent them.
 */
final readonly class ImportSubject
{
    /**
     * @param list<ImportColumn> $columns  in the order the template writes them
     * @param list<ImportSwitch> $switches the choices this company's person may tick for one run of the file
     */
    public function __construct(
        public string $key,
        public array $columns,
        public array $switches = [],
    ) {
    }

    /** @return list<string> the template's header row, and what a file's own header is matched against */
    public function keys(): array
    {
        return \array_map(static fn (ImportColumn $column): string => $column->key, $this->columns);
    }

    /**
     * The switches the request ticks that this subject offers; anything else it names is no switch of this file.
     *
     * @param list<string> $named
     *
     * @return list<string>
     */
    public function ticked(array $named): array
    {
        $offered = \array_map(static fn (ImportSwitch $switch): string => $switch->key, array_filter($this->switches, static fn (ImportSwitch $switch): bool => [] === $switch->choices));

        return array_values(array_intersect($offered, $named));
    }

    /**
     * The answer of every switch of this subject that is a choice, as the request names it, else the company's, else its
     * first; a key that names no such switch is no choice of this file. Null when the request names an answer a switch
     * does not offer.
     *
     * @param array<string, string>      $named
     * @param array<string, bool|string> $defaults where each switch starts, as ImportDefaults reads it
     *
     * @return array<string, string>|null
     */
    public function chosen(array $named, array $defaults = []): ?array
    {
        $chosen = [];
        foreach ($this->switches as $switch) {
            if ([] === $switch->choices) {
                continue;
            }
            $default = $defaults[$switch->key] ?? null;
            $answer = $switch->answer($named[$switch->key] ?? null, \is_string($default) ? $default : null);
            if (null === $answer) {
                return null;
            }
            $chosen[$switch->key] = $answer;
        }

        return $chosen;
    }

    public function column(string $key): ?ImportColumn
    {
        foreach ($this->columns as $column) {
            if ($column->key === $key) {
                return $column;
            }
        }

        return null;
    }
}
