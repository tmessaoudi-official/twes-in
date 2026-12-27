<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Account\Email;

/** The code that proves the new address is read by whoever asked for it. */
final readonly class EmailChangeCodeMail
{
    public function __construct(
        public string $to,
        #[\SensitiveParameter]
        public string $code,
        public string $locale,
        public int $validForMinutes,
    ) {
    }
}
