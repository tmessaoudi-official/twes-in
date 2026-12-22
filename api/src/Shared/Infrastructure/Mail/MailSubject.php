<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Mail;

use App\Shared\Application\Languages;

/**
 * What a person typed (a company's name, the product's), written into a mail's subject. A subject is bare text, where no
 * `<bdi>` can keep « Atelier S.A.R.L. » whole inside an Arabic sentence, so a value that reads the other way than the
 * mail's language is set between Unicode's own marks for it. One that reads the same way is left as it was typed: the
 * marks are characters too, and a mail client that searches or shows them has no reason to meet them.
 */
final readonly class MailSubject
{
    private const string FIRST_STRONG_ISOLATE = "\u{2068}";
    private const string POP_ISOLATE = "\u{2069}";
    /** The letters that read right to left: Hebrew, Arabic and the scripts beside them, and their presentation forms. */
    private const string RIGHT_TO_LEFT = '\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFF}';

    public function __construct(private Languages $languages)
    {
    }

    public function typed(string $value, string $locale): string
    {
        $otherWay = 'rtl' === $this->languages->direction($locale) ? '/[^\P{L}'.self::RIGHT_TO_LEFT.']/u' : '/['.self::RIGHT_TO_LEFT.']/u';

        return 1 === preg_match($otherWay, $value) ? self::FIRST_STRONG_ISOLATE.$value.self::POP_ISOLATE : $value;
    }
}
