<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Application;

/**
 * The payload field whose word picks a kind's sentence, as the bell picks it: a payment answered says « confirmé » or
 * « pas pu être confirmé » from its `decision`. A word outside the list keeps the kind's own sentence.
 */
final readonly class NotificationVariant
{
    /** @param non-empty-list<string> $values */
    public function __construct(
        public string $field,
        public array $values,
    ) {
    }
}
