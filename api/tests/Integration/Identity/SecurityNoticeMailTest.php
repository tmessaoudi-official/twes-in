<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Identity\Application\Security\LockEnd;
use App\Identity\Application\Security\SecurityChange;
use App\Identity\Application\Security\SecurityNoticeMail;
use App\Identity\Application\Security\SecurityNoticeMailer;
use App\Tests\Support\ShippedLanguages;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mime\Email;

/**
 * Every change to how an account signs in is told in every language the interface speaks: its own heading in the
 * subject, its own sentence, the passkey it concerns named as its owner typed it, and what to do if it was not them,
 * but where the installation's operator reset the factors, which the mail says instead.
 */
final class SecurityNoticeMailTest extends KernelTestCase
{
    public function testEveryChangeIsWrittenInEveryLanguageWithNoKeyLeftUntranslated(): void
    {
        self::bootKernel();
        $mailer = static::getContainer()->get(SecurityNoticeMailer::class);
        self::assertInstanceOf(SecurityNoticeMailer::class, $mailer);

        $languages = ShippedLanguages::catalogue()->interface();
        self::assertContains('ar', $languages);
        $written = 0;
        foreach ($languages as $language) {
            foreach (SecurityChange::cases() as $change) {
                $mailer->send(new SecurityNoticeMail('someone@twes.local', $language, $change, 'Téléphone de Nadia'));
                $mail = $this->lastMail();
                $html = (string) $mail->getHtmlBody();
                $where = "$language {$change->value}";

                self::assertSame('someone@twes.local', $mail->getTo()[0]->getAddress(), $where);
                self::assertStringNotContainsString('security_notice', (string) $mail->getSubject().$html, "$where: every text is found");
                self::assertStringContainsString('dir="'.('ar' === $language ? 'rtl' : 'ltr').'"', $html, $where);
                $passkey = \in_array($change, [SecurityChange::PasskeyAdded, SecurityChange::PasskeyRemoved], true);
                self::assertSame($passkey, str_contains($html, '<bdi dir="auto">Téléphone de Nadia</bdi>'), "$where: the passkey named only where it is the subject");
                ++$written;
            }
        }
        self::assertSame(\count($languages) * \count(SecurityChange::cases()), $written);
    }

    public function testEachChangeHasItsOwnSubjectAndWhatAnOperatorDidNeverAsksIfItWasYou(): void
    {
        self::bootKernel();
        $mailer = static::getContainer()->get(SecurityNoticeMailer::class);
        self::assertInstanceOf(SecurityNoticeMailer::class, $mailer);

        $subjects = [];
        foreach (SecurityChange::cases() as $change) {
            $mailer->send(new SecurityNoticeMail('someone@twes.local', 'fr', $change));
            $mail = $this->lastMail();
            $subjects[] = (string) $mail->getSubject();
            // What an operator did to the account was not the person's doing: no « if it was not you ».
            self::assertSame(
                !\in_array($change, [SecurityChange::FactorsReplaced, SecurityChange::FactorsReplacedPasskeysKept, SecurityChange::FactorsReplacedSecondStepOff, SecurityChange::PasskeysMoved, SecurityChange::OperatorDeactivated, SecurityChange::OperatorReactivated, SecurityChange::OperatorEndedSessions, SecurityChange::LockLiftedByOwner, SecurityChange::LockLiftedByOperator, SecurityChange::SessionsEndedByOwner], true),
                str_contains((string) $mail->getHtmlBody(), 'Si ce n’est pas vous'),
                $change->value,
            );
        }
        self::assertCount(\count(SecurityChange::cases()), array_unique($subjects));
        self::assertStringContainsString('Application d’authentification remplacée', implode("\n", $subjects));
    }

    /**
     * A lock is told with when it ends, as its reader writes a moment and in the zone named, and with the way to end it
     * now; never the « if it was you » of a change someone made, since nobody signed in to make it.
     */
    public function testALockIsToldWithWhenItEndsAndHowToEndItNow(): void
    {
        self::bootKernel();
        $mailer = static::getContainer()->get(SecurityNoticeMailer::class);
        self::assertInstanceOf(SecurityNoticeMailer::class, $mailer);

        $mailer->send(new SecurityNoticeMail('someone@twes.local', 'fr', SecurityChange::AccountLocked, lockEnd: new LockEnd('2026-10-25 14:30', 'Africa/Tunis', 'dmy')));
        $mail = $this->lastMail();
        $html = (string) $mail->getHtmlBody();

        self::assertSame('Sécurité de votre compte twes-in : Mot de passe verrouillé', str_replace("\u{a0}", ' ', (string) $mail->getSubject()));
        self::assertStringContainsString('jusqu’au 25/10/2026 14:30, heure d’Europe centrale (Tunis).', $html);
        self::assertStringContainsString('Mot de passe oublié', $html);
        self::assertStringNotContainsString('il n’y a rien à faire', $html);

        // Where the account has no zone of its own the moment is universal time, which has a name in every language too.
        $universal = ['fr' => 'temps universel coordonné', 'en' => 'Coordinated Universal Time', 'ar' => 'التوقيت العالمي المنسق'];
        foreach (ShippedLanguages::catalogue()->interface() as $language) {
            $mailer->send(new SecurityNoticeMail('someone@twes.local', $language, SecurityChange::AccountLocked, lockEnd: new LockEnd('2026-10-25 14:30', 'UTC')));
            $html = (string) $this->lastMail()->getHtmlBody();
            self::assertStringNotContainsString('security_notice', $html, $language);
            self::assertStringContainsString($universal[$language], $html, $language);
            self::assertDoesNotMatchRegularExpression('#UTC|[A-Z][a-z]+/[A-Z][a-z]+#', strip_tags($html), "$language: a zone's identifier is a code, not a word");
            self::assertStringContainsString('14:30', $html, $language);
        }
    }

    /** Locked by wrong codes, the password was right: its owner is told to change it, not that someone guesses at it. */
    public function testALockSetByWrongCodesSaysThePasswordIsKnown(): void
    {
        self::bootKernel();
        $mailer = static::getContainer()->get(SecurityNoticeMailer::class);
        self::assertInstanceOf(SecurityNoticeMailer::class, $mailer);

        $mailer->send(new SecurityNoticeMail('someone@twes.local', 'fr', SecurityChange::SecondFactorLocked, lockEnd: new LockEnd('2026-10-25 14:30', 'Africa/Tunis', 'dmy')));
        $html = (string) $this->lastMail()->getHtmlBody();

        self::assertStringContainsString('jusqu’au 25/10/2026 14:30, heure d’Europe centrale (Tunis).', $html);
        self::assertStringContainsString('votre mot de passe est connu de quelqu’un d’autre', $html);
        self::assertStringNotContainsString('tente de deviner votre mot de passe', $html);
        self::assertStringNotContainsString('il n’y a rien à faire', $html);
    }

    private function lastMail(): Email
    {
        $messages = self::getMailerMessages();
        $mail = end($messages);
        self::assertInstanceOf(Email::class, $mail);

        return $mail;
    }
}
