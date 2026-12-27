<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Mail;

use App\Identity\Application\Account\Email\EmailChangeCodeMail;
use App\Identity\Application\Account\Email\EmailChangeMailer;
use App\Shared\Infrastructure\Mail\MailSubject;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class SymfonyEmailChangeMailer implements EmailChangeMailer
{
    public function __construct(
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private MailSubject $subjects,
        #[Autowire(param: 'app.mail.sender')]
        private string $sender,
        #[Autowire(param: 'app.product_name')]
        private string $productName,
    ) {
    }

    public function sendCode(EmailChangeCodeMail $mail): void
    {
        $this->send($mail->to, $mail->locale, 'email_change.subject', 'email/email_change.html.twig', [
            'code' => $mail->code,
            'validForMinutes' => $mail->validForMinutes,
        ]);
    }

    public function sendTaken(string $to, string $locale): void
    {
        $this->send($to, $locale, 'email_change.taken.subject', 'email/email_change_taken.html.twig', []);
    }

    /** @param array<string, int|string> $context */
    private function send(string $to, string $locale, string $subject, string $template, array $context): void
    {
        $this->mailer->send(
            (new TemplatedEmail())
                ->from($this->sender)
                ->to($to)
                ->subject($this->translator->trans($subject, ['%product%' => $this->subjects->typed($this->productName, $locale)], 'emails', $locale))
                ->htmlTemplate($template)
                ->locale($locale)
                ->context([...$context, 'productName' => $this->productName]),
        );
    }
}
