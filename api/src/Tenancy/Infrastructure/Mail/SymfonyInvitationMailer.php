<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Mail;

use App\Shared\Infrastructure\Mail\MailFigures;
use App\Shared\Infrastructure\Mail\MailSubject;
use App\Tenancy\Application\Invitation\InvitationMail;
use App\Tenancy\Application\Invitation\InvitationMailer;
use App\Tenancy\Application\Seed\SeedPlatform;
use App\Texts\Application\TextsInForce;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sends the invitation over the configured DSN, rendered from a Twig template in the company's language. The alias is
 * stated rather than inferred: the demo fixtures add a second implementation of the port (a dev/test decorator that
 * remembers where each invitation was mailed), and a port with two implementations loses the alias Symfony writes for
 * a port with one.
 */
#[AsAlias(InvitationMailer::class)]
final readonly class SymfonyInvitationMailer implements InvitationMailer
{
    public function __construct(
        private MailerInterface $mailer,
        private TextsInForce $texts,
        private TranslatorInterface $translator,
        private MailSubject $subjects,
        private MailFigures $figures,
        #[Autowire(param: 'app.mail.sender')]
        private string $sender,
        #[Autowire(param: 'app.product_name')]
        private string $productName,
    ) {
    }

    public function send(InvitationMail $mail): void
    {
        // In the wording the company gives its texts, else the installation's.
        $this->texts->for($mail->companyId, function () use ($mail): void {
            $this->write($mail);
        });
    }

    private function write(InvitationMail $mail): void
    {
        $subject = $this->translator->trans(
            'invitation.subject',
            ['%company%' => $this->subjects->typed($mail->companyName, $mail->locale), '%product%' => $this->subjects->typed($this->productName, $mail->locale)],
            'emails',
            $mail->locale,
        );

        $this->mailer->send(
            (new TemplatedEmail())
                ->from($this->sender)
                ->to($mail->to)
                ->subject($subject)
                ->htmlTemplate('email/invitation.html.twig')
                ->locale($mail->locale)
                ->context([
                    'companyName' => $mail->companyName,
                    'roleName' => $mail->roleName,
                    'builtInRole' => isset(SeedPlatform::BUILT_IN_ROLES[$mail->roleName]),
                    'invitedByName' => $mail->invitedByName,
                    'acceptUrl' => $mail->acceptUrl,
                    // Written as every mail writes a moment: in the company's zone, then in its order of a day.
                    'expires' => $this->figures->moment($mail->expiresAt->setTimezone(new \DateTimeZone($mail->timezone))->format('Y-m-d H:i'), $mail->locale, $mail->dateFormat),
                    'productName' => $this->productName,
                ]),
        );
    }
}
