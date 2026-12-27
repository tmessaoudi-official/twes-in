<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Mail;

use App\Identity\Application\Security\SecurityChange;
use App\Identity\Application\Security\SecurityNoticeMail;
use App\Identity\Application\Security\SecurityNoticeMailer;
use App\Shared\Infrastructure\Mail\MailFigures;
use App\Shared\Infrastructure\Mail\MailSubject;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class SymfonySecurityNoticeMailer implements SecurityNoticeMailer
{
    public function __construct(
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private MailSubject $subjects,
        private MailFigures $figures,
        #[Autowire(param: 'app.mail.sender')]
        private string $sender,
        #[Autowire(param: 'app.product_name')]
        private string $productName,
    ) {
    }

    public function send(SecurityNoticeMail $mail): void
    {
        $change = $mail->change->value;
        $heading = $this->translator->trans("security_notice.$change.heading", [], 'emails', $mail->locale);
        $lockEnd = $mail->change->isALock() ? $mail->lockEnd : null;
        $this->mailer->send(
            (new TemplatedEmail())
                ->from($this->sender)
                ->to($mail->to)
                ->subject($this->translator->trans('security_notice.subject', ['%product%' => $this->subjects->typed($this->productName, $mail->locale), '%change%' => $heading], 'emails', $mail->locale))
                ->htmlTemplate('email/security_notice.html.twig')
                ->locale($mail->locale)
                ->context([
                    'change' => $change,
                    'passkeyName' => \in_array($mail->change, [SecurityChange::PasskeyAdded, SecurityChange::PasskeyRemoved], true) ? $mail->passkeyName : null,
                    // Made by the installation, the person is told what to do next, not asked whether it was them.
                    'fromServer' => $mail->change->byTheInstallation(),
                    // Locked, the person cannot sign in to check anything: they are told when it ends and how to end it now.
                    'locked' => $mail->change->isALock(),
                    // Locked by wrong codes, the password was right: changing it is what ends the danger.
                    'passwordKnown' => \in_array($mail->change, [SecurityChange::SecondFactorLocked, SecurityChange::SecondFactorAddressLocked], true),
                    'lockedUntil' => null === $lockEnd ? null : $this->figures->moment($lockEnd->moment, $mail->locale, $lockEnd->dateFormat),
                    'zone' => $lockEnd?->zone,
                    // The address told no longer opens the account: nothing it could do itself is offered.
                    'addressLeft' => SecurityChange::EmailChanged === $mail->change,
                    'productName' => $this->productName,
                ]),
        );
    }
}
