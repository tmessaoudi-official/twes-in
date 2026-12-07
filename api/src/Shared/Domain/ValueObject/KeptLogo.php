<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Domain\ValueObject;

use Symfony\Component\Uid\Uuid;

/**
 * The logo a document kept when it was issued, validated or sent: the stored file it printed, or none when the company
 * had no logo that day. A design holding none of these reads the company's logo as it is now: a draft, a preview, a
 * reprint in today's look, and a document kept before logos were.
 */
final readonly class KeptLogo
{
    /** The key a document's print settings carry once it kept its logo, the file itself in a column of its own. */
    public const string KEPT = 'logoKept';

    public function __construct(public ?Uuid $fileId)
    {
    }
}
