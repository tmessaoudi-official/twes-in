<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Domain\ValueObject;

/**
 * The wording a document's printed labels had when it was issued, validated or sent: each label the company or the
 * operator had worded their own way that day, by its key, in the document's language. A label it does not name printed
 * as the release ships it, so it prints so again, whatever has been worded since. Only what was worded is kept: the
 * shipped texts move with the templates that read them. A design holding none reads the wording in force now: a draft,
 * a preview, a reprint in today's look, and a document kept before wordings were.
 */
final readonly class KeptWording
{
    /** The key a document's print settings carry the kept wording under. */
    public const string KEPT = 'wordingKept';

    /** @param array<string, string> $labels each worded label's text, by its key in the printed labels' domain */
    public function __construct(public array $labels = [])
    {
    }

    /** What a document's print settings hold under KEPT, or null for one that kept none. */
    public static function fromStored(mixed $stored): ?self
    {
        if (!\is_array($stored)) {
            return null;
        }
        $labels = [];
        foreach ($stored as $key => $text) {
            if (\is_string($key) && \is_string($text)) {
                $labels[$key] = $text;
            }
        }

        return new self($labels);
    }
}
