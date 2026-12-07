<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Approval;

use App\Identity\Domain\Repository\UserRepository;
use App\Tenancy\Domain\Repository\CompanyRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * The worker's part of a decision's mail: written to the owner's address, in their language as it is when it is sent,
 * naming the company as it is named then. An owner or a company that is gone is mailed nothing.
 */
final readonly class MailCompanyDecision
{
    public function __construct(
        private CompanyRepository $companies,
        private UserRepository $users,
        private CompanyApprovalMailer $mailer,
        #[Autowire(param: 'app.signup.login_url')]
        private string $loginUrl,
    ) {
    }

    public function handle(Uuid $companyId, Uuid $ownerId, CompanyDecision $decision, ?string $reason): void
    {
        $company = $this->companies->ofId($companyId);
        $owner = $this->users->ofId($ownerId);
        if (null === $company || null === $owner) {
            return;
        }
        $to = $owner->getEmail()->value;
        match ($decision) {
            CompanyDecision::Approved => $this->mailer->approved(new CompanyApprovedMail($to, $company->getName(), $this->loginUrl, $owner->getLocale(), $company->getId())),
            CompanyDecision::Restored => $this->mailer->restored(new CompanyApprovedMail($to, $company->getName(), $this->loginUrl, $owner->getLocale(), $company->getId())),
            CompanyDecision::Suspended => $this->mailer->suspended(new CompanyDecisionMail($to, $company->getName(), $owner->getLocale(), $reason, $company->getId())),
            CompanyDecision::Refused => $this->mailer->refused(new CompanyDecisionMail($to, $company->getName(), $owner->getLocale(), $reason, $company->getId())),
        };
    }
}
