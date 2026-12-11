<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Infrastructure\TaxUse;

use App\Fiscal\Application\TaxUse\TaxUseCatalogue;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Shared\Infrastructure\Doctrine\SchemaLinks;
use Doctrine\DBAL\Connection;

/**
 * Every column that may name a tax is read by a declaration of what a change reaches, or says here why no change reaches
 * what it holds: one forgotten, and a new document kind carrying taxes would be issued at a rate no dialog warned of.
 * A column may name a tax by a foreign key to `tax_component`, or inside a JSON or array column whose name says tax.
 * A tax named inside a setting's value (the late fees' line taxes, an import's default taxes) is in no column of its
 * own, so this reads it not: it is a default for what is written next, as the customer's and the product's are.
 */
final class TaxUseCoverage
{
    /** What no change of a tax or a regime reaches, and why. */
    public const array KEPT = [
        'customer.default_tax_component_ids' => 'A default put on the next line written for the customer; a line already written keeps what it took.',
        'product.default_tax_component_ids' => 'A default put on the next line written with the product; a line already written keeps what it took.',
        'invoice.fixed_taxes' => 'What an issued invoice charged, kept as issued.',
        'invoice.tax_breakdown' => 'What an issued invoice charged, kept as issued.',
    ];

    /** @return list<string> each column naming a tax that nothing reads and nothing excuses, and each excuse no column needs */
    public static function unaccounted(Connection $connection, TaxUseCatalogue $catalogue): array
    {
        $schema = new SchemaLinks($connection);
        $holders = [];
        foreach ($schema->foreignKeys() as $key) {
            if ('tax_component' === $key['target']) {
                $holders[$key['table'].'.'.$key['column']] = true;
            }
        }
        foreach ($connection->fetchAllAssociative(
            "SELECT table_name::text AS \"table\", column_name::text AS \"column\" FROM information_schema.columns WHERE table_schema = current_schema() AND data_type IN ('json', 'jsonb', 'ARRAY') AND column_name LIKE '%tax%' ORDER BY 1, 2",
        ) as $column) {
            $holders[Rows::text($column['table']).'.'.Rows::text($column['column'])] = true;
        }
        ksort($holders);
        $read = $catalogue->holders();
        $unaccounted = [];
        foreach (array_keys($holders) as $holder) {
            if (!isset($read[$holder]) && !isset(self::KEPT[$holder])) {
                $unaccounted[] = \sprintf('%s may name a tax and nothing says what a change of it reaches', $holder);
            }
        }
        foreach ([...array_keys($read), ...array_keys(self::KEPT)] as $holder) {
            if (!isset($holders[$holder])) {
                $unaccounted[] = \sprintf('%s is read or excused but names no tax in the schema', $holder);
            }
        }

        return $unaccounted;
    }
}
