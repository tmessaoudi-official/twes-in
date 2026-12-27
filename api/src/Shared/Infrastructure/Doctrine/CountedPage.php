<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\CountWalker;
use Doctrine\ORM\Tools\Pagination\Paginator;

/**
 * One page of a list and how many rows the whole of it holds, for a query whose joins each reach one row at most (a
 * document's customer, a product's category): no row comes twice, so the count is a plain COUNT(id). Doctrine's own
 * defaults guard against a join that repeats rows: a SELECT DISTINCT of every column, 8.4 s at a million invoices, or a
 * COUNT(DISTINCT id), which sorts every id of the list to count them. A list that must reach many rows of another table
 * asks for them with EXISTS.
 */
final class CountedPage
{
    private function __construct()
    {
    }

    /** @return Paginator<mixed> each list says what its rows are */
    public static function of(QueryBuilder $query): Paginator
    {
        return new Paginator($query->getQuery()->setHint(CountWalker::HINT_DISTINCT, false), fetchJoinCollection: false)->setUseOutputWalkers(false);
    }
}
