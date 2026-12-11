<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Infrastructure\TaxUse;

use App\Fiscal\Application\TaxUse\TaxUses;

/**
 * The one way a module's statement asks whether a document's tax rows hold a tax a change reaches, so every module
 * reads `TaxUses` alike: a component named, or a component of a family named. The module writes the rows it owns; this
 * names `tax_component`, the Fiscal context's own table every module reads.
 */
final class TaxUseSql
{
    /**
     * A condition true when the tax column holds a tax the change reaches, its parameters `:tax_components` and
     * `:tax_families`, which `parameters()` binds.
     */
    public static function reaches(string $taxComponentColumn): string
    {
        return '('.$taxComponentColumn.' = ANY(CAST(:tax_components AS uuid[])) OR EXISTS (SELECT 1 FROM tax_component tc WHERE tc.id = '.$taxComponentColumn.' AND tc.family = ANY(CAST(:tax_families AS text[]))))';
    }

    /**
     * The condition a module's statement ends on: the document carries a tax reached, or, for the families a regime
     * allows (`TaxUses::$lacking`), carries none of them. `$carries` is one parenthesized or EXISTS condition.
     */
    public static function holds(TaxUses $uses, string $carries): string
    {
        return $uses->lacking ? 'NOT '.$carries : $carries;
    }

    /** @return array{tax_components: string, tax_families: string} */
    public static function parameters(TaxUses $uses): array
    {
        return ['tax_components' => self::array($uses->componentIds()), 'tax_families' => self::array($uses->familyValues())];
    }

    /** @param list<string> $values ids or family names: none holds a comma, a quote or a brace */
    private static function array(array $values): string
    {
        return '{'.implode(',', $values).'}';
    }
}
