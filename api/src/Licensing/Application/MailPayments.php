<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Application;

use App\Fiscal\Application\CurrencyScales;
use App\Identity\Domain\Repository\UserRepository;
use App\Licensing\Domain\Repository\PaymentDeclarationRepository;
use App\Licensing\Domain\ValueObject\DeclarationStatus;
use App\Settings\Application\ReaderFormats;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * The worker's part of a payment's mails: written to the reader's address, in their language and formats as they are
 * when it is sent. A declaration decided before its mail left is not mailed to the operator any more, the decision
 * being what they would act on; a reader who is gone is mailed nothing.
 */
final readonly class MailPayments
{
    public function __construct(
        private PaymentDeclarationRepository $declarations,
        private UserRepository $users,
        private SubscriptionMailer $mailer,
        private CurrencyScales $scales,
        private ReaderFormats $formats,
        #[Autowire(param: 'app.signup.login_url')]
        private string $loginUrl,
        #[Autowire(param: 'app.platform_url')]
        private string $platformUrl,
    ) {
    }

    public function declared(Uuid $declarationId, Uuid $operatorId): void
    {
        $declaration = $this->declarations->ofId($declarationId);
        $operator = $this->users->ofId($operatorId);
        if (null === $declaration || null === $operator || DeclarationStatus::Declared !== $declaration->getStatus()) {
            return;
        }
        $formats = $this->formats->of($operatorId, null);
        $this->mailer->paymentDeclared(new PaymentDeclaredMail(
            $operator->getEmail()->value,
            $operator->getLocale(),
            $declaration->getCompany()->getName(),
            $declaration->getAmount(),
            $declaration->getCurrency(),
            $this->scales->of($declaration->getCurrency()),
            $declaration->getMethod()->value,
            $declaration->getPaidOn()->format('Y-m-d'),
            $declaration->getReference(),
            $this->platformUrl,
            $formats['dateFormat'],
            $formats['numberFormat'],
        ));
    }

    public function decided(Uuid $declarationId, Uuid $ownerId, ?\DateTimeImmutable $paidThrough): void
    {
        $declaration = $this->declarations->ofId($declarationId);
        $owner = $this->users->ofId($ownerId);
        if (null === $declaration || null === $owner) {
            return;
        }
        $company = $declaration->getCompany();
        $formats = $this->formats->of($ownerId, $company->getId());
        $this->mailer->paymentDecided(new PaymentDecidedMail(
            $owner->getEmail()->value,
            $owner->getLocale(),
            $company->getName(),
            DeclarationStatus::Confirmed === $declaration->getStatus(),
            $declaration->getAmount(),
            $declaration->getCurrency(),
            $this->scales->of($declaration->getCurrency()),
            $paidThrough?->setTimezone(new \DateTimeZone($company->getTimezone()))->format('Y-m-d'),
            $declaration->getDecisionNote(),
            $this->loginUrl,
            $formats['dateFormat'],
            $formats['numberFormat'],
            $company->getId(),
        ));
    }
}
