<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Account\Email;

/** What a code typed for a waiting change of address came to. */
enum EmailChangeAnswer
{
    case Changed;
    case WrongCode;
    /** No change waits any more: past its time, taken back, or its last wrong code just given. */
    case Over;
    /** The right code, for an address another account took since it was asked for. */
    case Taken;
}
