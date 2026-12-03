<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Audit\Application;

/**
 * The values entries kept from before the journal held names only (`NamesOnly`): an address, a phone, an IBAN or a name
 * an entry's changes still hold. The application's own role cannot rewrite the journal, so only the schema's owner forgets
 * them, each value becoming "erased" as an erased address does, and only from the console, after a labelled backup.
 */
interface JournalValues
{
    /**
     * How many entries still hold such a value, and how many values they hold; nothing is changed.
     *
     * @return array{entries: int, values: int}
     */
    public function held(): array;

    /**
     * Every such value made "erased", in one transaction, nothing else of an entry changed.
     *
     * @return array{entries: int, values: int} what was forgotten
     */
    public function forget(): array;
}
