<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Tenancy;

use App\Tenancy\Application\Invitation\InvitationMail;
use App\Tenancy\Application\Invitation\InvitationMailer;
use App\Tenancy\Application\Seed\SeedPlatform;
use App\Tests\Support\ShippedLanguages;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mime\Email;

/**
 * An invitation says the role in the reader's words: a built-in one as the screens name it in the mail's language, a
 * company's own by the name the company gave it, never a role's code nor a translation's key.
 */
final class InvitationMailTest extends KernelTestCase
{
    private const string TEXTS = __DIR__.'/../../../../web/public/i18n';

    public function testEveryBuiltInRoleIsSaidInTheMailsLanguageAsTheScreensSayIt(): void
    {
        $written = 0;
        foreach (ShippedLanguages::catalogue()->interface() as $language) {
            $screens = json_decode((string) file_get_contents(self::TEXTS.'/'.$language.'.json'), true);
            self::assertIsArray($screens);
            self::assertIsArray($screens['roles'] ?? null);
            foreach (array_keys(SeedPlatform::BUILT_IN_ROLES) as $role) {
                $name = $screens['roles'][$role] ?? null;
                self::assertIsString($name);
                self::assertStringEndsWith(" $name.", $this->roleLine($role, $language), "$role ($language)");
                ++$written;
            }
        }
        self::assertSame(\count(ShippedLanguages::catalogue()->interface()) * 5, $written, 'every built-in role in every language');
    }

    public function testACompanysOwnRoleIsSaidByTheNameItWasGiven(): void
    {
        foreach (ShippedLanguages::catalogue()->interface() as $language) {
            self::assertStringEndsWith(' barista.', $this->roleLine('barista', $language), $language);
        }
    }

    /** The sentence naming the role, as it is read: the second paragraph, after who invited. */
    private function roleLine(string $role, string $language): string
    {
        static::getContainer()->get(InvitationMailer::class)->send(new InvitationMail('someone@twes.local', 'Acme', $role, 'Nadia', 'https://twes.local/invitations/token', $language, 'Africa/Tunis', new \DateTimeImmutable('2026-10-25 14:30')));
        $messages = self::getMailerMessages();
        $mail = end($messages);
        self::assertInstanceOf(Email::class, $mail);
        preg_match_all('#<p[^>]*>(.*?)</p>#s', (string) $mail->getHtmlBody(), $lines);

        return html_entity_decode(strip_tags($lines[1][1] ?? self::fail('the mail has a second line')), \ENT_QUOTES | \ENT_HTML5);
    }
}
