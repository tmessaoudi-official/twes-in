<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * A person locked out looks for what the two-step page gave them, under the name it gave it: a passkey is « مفتاح المرور »
 * and a recovery code « رمز النجدة » (docs/i18n/ar-glossary.md). The web's i18n-parity.spec.ts holds the screens to it.
 */
final class ArabicSignInNames
{
    /** What the text calls either by another name, whatever its vowel signs; null when it names them as the screens do. */
    public static function otherIn(string $text): ?string
    {
        $bare = (string) preg_replace('/\p{Mn}/u', '', $text);
        $other = '/مف(?:تاح|اتيح)\S*\s(?:ال)?دخول|رم(?:ز|وز)\S*\s(?:ال)?(?:استرداد|استعادة|استرجاع|احتياطي)/u';

        return 1 === preg_match($other, $bare, $found) ? $found[0] : null;
    }
}
