<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Audit\Application;

/** The codes whose words on the screen hold what was typed: any one of them finds an entry. */
final readonly class SaidInJournal
{
    /**
     * @param list<string> $actions        the actions, `customer.merged`
     * @param list<string> $entityTypes    the kinds of record, `customer`
     * @param bool         $nobody         the word for an entry nobody made
     * @param bool         $deletedAccount the word for an entry whose author's account is gone
     */
    public function __construct(
        public array $actions = [],
        public array $entityTypes = [],
        public bool $nobody = false,
        public bool $deletedAccount = false,
    ) {
    }
}
