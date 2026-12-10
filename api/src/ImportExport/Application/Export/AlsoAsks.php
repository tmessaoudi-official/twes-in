<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Application\Export;

/**
 * A list whose screen asks more than one permission, such as the stock's worth, read with the stock and with what it
 * cost: its file asks every one of them, so it shows nobody what the list would not, and someone missing one meets the
 * list's own answer, a company that keeps no such list.
 */
interface AlsoAsks extends DeclaresExport
{
    /** @return list<string> the permissions asked beside `permission()` */
    public function alsoAsks(): array;
}
