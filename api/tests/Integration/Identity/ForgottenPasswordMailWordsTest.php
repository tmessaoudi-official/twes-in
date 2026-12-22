<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Tests\Support\ShippedLanguages;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A security mail sends somebody who cannot sign in to a link of the sign-in page: it quotes the words that link says,
 * in each language, or the person looks for one that is not there. A sentence may leave the question mark out.
 */
final class ForgottenPasswordMailWordsTest extends KernelTestCase
{
    public function testTheMailsQuoteTheSignInPagesOwnLink(): void
    {
        $translator = static::getContainer()->get(TranslatorInterface::class);
        foreach (ShippedLanguages::catalogue()->interface() as $language) {
            $screens = json_decode((string) file_get_contents(__DIR__.'/../../../../web/public/i18n/'.$language.'.json'), true);
            $forgot = \is_array($screens) && \is_array($screens['auth'] ?? null) && \is_array($screens['auth']['login'] ?? null) ? $screens['auth']['login']['forgot'] ?? null : null;
            self::assertIsString($forgot, "$language: the sign-in page's link was read");
            foreach (['unlock', 'code_locked_not_you', 'locked_out'] as $sentence) {
                $said = $translator->trans('security_notice.'.$sentence, [], 'emails', $language);
                self::assertSame(1, preg_match('/[«“]\s*(.+?)\s*[»”]/u', $said, $quoted), "$language: $sentence quotes the link");
                self::assertSame(self::unasked($forgot), self::unasked($quoted[1] ?? ''), "$language: security_notice.$sentence");
            }
        }
    }

    private static function unasked(string $label): string
    {
        return (string) preg_replace('/\s*[?؟]$/u', '', $label);
    }
}
