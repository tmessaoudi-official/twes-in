<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\UnvalidatedRequests;
use Symfony\Component\Routing\Route;

/** What the sweeps of the company guard share: a request each route under a company carries as far as the guard. */
trait GuardSweep
{
    use RouteSweep;

    /**
     * What a route reads of its request before it asks who is calling, its body or a GET's query: without it, the answer
     * is about the request, the same for everyone.
     */
    private const array READ_FIRST = [
        'GET /api/companies/{companyId}/customer-screen/products' => ['q' => 'tour'],
        'GET /api/companies/{companyId}/product-labels' => ['productId' => ['01980000-0000-7000-8000-000000000000']],
        'GET /api/companies/{companyId}/product-scan' => ['code' => '1'],
        'GET /api/companies/{companyId}/record-merges/preview' => ['subject' => 'customer'],
        'GET /api/companies/{companyId}/reports/{key}/documents' => ['row' => '1'],
        'GET /api/companies/{companyId}/stock-options/receipt-cost' => ['productId' => '01980000-0000-7000-8000-000000000000'],
        'POST /api/companies/{companyId}/record-merges' => ['subject' => 'customer'],
        'POST /api/companies/{companyId}/record-removals' => ['subject' => 'customer'],
        'POST /api/companies/{companyId}/scan-pairings/{id}/echo' => ['id' => '01980000-0000-7000-8000-000000000000', 'outcome' => 'done', 'message' => 'scan.done'],
    ];

    /** What the company guard says of a company that is none of the caller's business, and of a permission they lack. */
    private const string NO_SUCH_COMPANY = 'No such company.';

    /** Sends a route a request that reaches the company guard: its fields unchecked, a tab named, what it reads first given. */
    private function reachTheGuard(string $method, Route $route, string $path): void
    {
        $read = self::READ_FIRST["$method {$route->getPath()}"] ?? [];
        $server = [UnvalidatedRequests::ASKED => '1', 'HTTP_X_TAB' => 'sweep'];
        'GET' === $method
            ? $this->sendJson($method, $path.([] === $read ? '' : '?'.http_build_query($read)), server: $server)
            : $this->sendJson($method, $path, $read, server: $server);
    }
}
