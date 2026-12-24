<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use Doctrine\ORM\QueryBuilder;

/**
 * The order a paged list asks for (docs/SPEC.md § 7, lists at scale). A row with nothing in the sorted column comes
 * last whichever the direction, where PostgreSQL alone would put it first when descending; DQL has no NULLS LAST, so a
 * hidden CASE sorts ahead of the column. A last expression, the row's number, breaks every tie so a page never shifts.
 */
final class ListOrder
{
    /**
     * @param array<string, 'asc'|'desc'>                 $order    what the request asked for, in the order it applies
     * @param array<string, string|array{string, string}> $columns  the DQL expression each sort key reads; or that
     *                                                              expression and the condition under which it is empty, where DQL
     *                                                              orders by an expression it cannot test for null (a CASE)
     * @param list<string>                                $nullable the sort keys whose column may be empty
     * @param \SortDirection                              $tieFirst which end of the tie-break comes first: a list whose own order is
     *                                                              newest-first settles ties that way too
     * @param list<string>                                $numbers  the sort keys holding the number a series gave a document,
     *                                                              the shorter first, so that 9 comes before 10; a number people
     *                                                              type, a customer's, is read as the text it is
     */
    public static function apply(QueryBuilder $query, array $order, array $columns, array $nullable, string $tieBreak, \SortDirection $tieFirst = \SortDirection::Ascending, array $numbers = []): QueryBuilder
    {
        foreach ($order as $sort => $direction) {
            $column = $columns[$sort] ?? throw new \InvalidArgumentException("This list is not sorted by $sort.");
            [$column, $empty] = \is_array($column) ? $column : [$column, "$column IS NULL"];
            if (\in_array($sort, $nullable, true)) {
                $alias = 'empty_'.$sort;
                // order-tie: the tie-break below goes last.
                $query->addSelect("CASE WHEN $empty THEN 1 ELSE 0 END AS HIDDEN $alias")->addOrderBy($alias, \SortDirection::Ascending);
            }
            if (\in_array($sort, $numbers, true)) {
                // order-tie: the tie-break below goes last.
                $query->addSelect("LENGTH($column) AS HIDDEN length_$sort")->addOrderBy('length_'.$sort, self::direction($direction));
            }
            // order-tie: the tie-break below goes last.
            $query->addOrderBy($column, self::direction($direction));
        }

        // order-tie: each caller's tie-break is judged where it calls.
        return $query->addOrderBy($tieBreak, $tieFirst);
    }

    /**
     * The direction a request asked for, said as Doctrine takes it.
     *
     * @param 'asc'|'desc' $asked
     */
    public static function direction(string $asked): \SortDirection
    {
        return match ($asked) {
            'asc' => \SortDirection::Ascending,
            'desc' => \SortDirection::Descending,
        };
    }
}
