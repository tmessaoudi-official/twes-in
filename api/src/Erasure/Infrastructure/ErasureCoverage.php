<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Erasure\Infrastructure;

use App\Erasure\Application\DeclaresErasure;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Infrastructure\Doctrine\SchemaLinks;
use Doctrine\DBAL\Connection;

/**
 * What the database has that the erasure was not told about: a table no longer there that a part still erases, and a
 * column reaching a table a part erases that no step copies and no reference classifies. A column reaches a table by
 * its foreign key, or, with none, by its name (`model_invoice_id`, `spot_id` for `venue_spot`); a column that may name
 * rows of any table (`entity_id`, `source_id`) must be classified once, whatever it names, and a setting's `level_id`
 * for each erased table its level may be called after. A step copies a column for its own part alone: another part
 * erasing the same table says for itself what goes with it.
 */
final class ErasureCoverage
{
    /** Columns naming a row of whichever table another column of theirs says. */
    private const array ANY_TABLE = ['entity_id', 'source_id', 'subject_id', 'record_id'];
    /** The column naming, in a setting, the record of the table its level is called after. */
    private const string LEVEL_ID = 'level_id';
    /** What a table whose rows are archived rather than taken has. */
    private const array ARCHIVED_BY = ['is_active', 'version', 'merged_into_id'];

    /**
     * @param iterable<DeclaresErasure> $declarations
     *
     * @return list<string>
     */
    public static function unaccounted(Connection $connection, iterable $declarations): array
    {
        $schema = new SchemaLinks($connection);
        $steps = [];
        $references = [];
        foreach ($declarations as $declaration) {
            $steps = [...$steps, ...$declaration->steps()];
            $references = [...$references, ...$declaration->references()];
        }
        /** @var array<string, list<string>> $erased the parts erasing each table */
        $erased = [];
        foreach ($steps as $step) {
            $erased[$step->table] = array_values(array_unique([...$erased[$step->table] ?? [], $step->part]));
        }

        $out = [];
        $tables = $schema->tables();
        $columns = $schema->columns();
        foreach ($steps as $step) {
            if (!\in_array($step->table, $tables, true)) {
                $out[] = \sprintf('%s no longer exists, and the part %s still erases it', $step->table, $step->part);
            }
            foreach (null === $step->archived ? [] : self::ARCHIVED_BY as $column) {
                if (!\in_array("$step->table.$column", $columns, true)) {
                    $out[] = \sprintf('%s is archived by the part %s and has no %s', $step->table, $step->part, $column);
                }
            }
        }

        $covered = [];
        foreach ($steps as $step) {
            if (null !== $step->parentTable && null !== $step->parentColumn) {
                $covered[] = "$step->table.$step->parentColumn>$step->parentTable@$step->part";
                if (\in_array($step->parentColumn, self::ANY_TABLE, true)) {
                    $covered[] = "$step->table.$step->parentColumn>*";
                }
            }
        }
        foreach ($references as $reference) {
            $covered[] = "$reference->table.$reference->column>".($reference->target ?? '*');
        }
        /** @return list<string> what says the parts erasing the target have nothing about the column */
        $unclassified = static function (string $table, string $column, string $target) use ($covered, $erased): array {
            if (\in_array("$table.$column>$target", $covered, true) || \in_array("$table.$column>*", $covered, true)) {
                return [];
            }
            $parts = array_filter($erased[$target] ?? [], static fn (string $part): bool => !\in_array("$table.$column>$target@$part", $covered, true));

            return \array_map(static fn (string $part): string => \sprintf('%s.%s points at %s, which the part %s erases, and is neither copied nor classified', $table, $column, $target, $part), array_values($parts));
        };

        // `vendor_id` names a vendor, there being a table of vendors, and not a `product_vendor`.
        $names = static fn (string $column, string $target): bool => SchemaLinks::namedAfter($column, $target) && ($column === $target.'_id' || !\in_array(substr($column, 0, -3), $tables, true));

        $keyed = [];
        foreach ($schema->foreignKeys() as ['table' => $table, 'column' => $column, 'target' => $target]) {
            $keyed[] = "$table.$column";
            array_push($out, ...$unclassified($table, $column, $target));
        }

        foreach ([...$schema->columnsOfType('uuid'), ...$schema->columnsOfType('character varying')] as ['table' => $table, 'column' => $column]) {
            if (\in_array("$table.$column", $keyed, true)) {
                continue;
            }
            if (\in_array($column, self::ANY_TABLE, true)) {
                if ([] !== $erased && !\in_array("$table.$column>*", $covered, true)) {
                    $out[] = \sprintf('%s.%s may name rows of any table, the erased ones included, and is not classified', $table, $column);
                }
                continue;
            }
            foreach (array_keys($erased) as $target) {
                if (self::LEVEL_ID === $column ? null !== SettingLevel::tryFrom($target) : $names($column, $target)) {
                    array_push($out, ...$unclassified($table, $column, $target));
                }
            }
        }

        return array_values(array_unique($out));
    }
}
