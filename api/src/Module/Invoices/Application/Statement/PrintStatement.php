<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application\Statement;

use App\Module\Customers\Application\CustomerNotFound;
use App\Module\Customers\Domain\Repository\CustomerRepository;
use App\Module\Customers\Domain\ValueObject\CustomerSnapshot;
use App\Settings\Application\DocumentFormats;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\PdfRenderer;
use App\Shared\Application\PdfRenderingFailed;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use App\Tenancy\Domain\ValueObject\SellerSnapshot;
use Symfony\Component\Uid\Uuid;

/**
 * A customer's statement of account as a PDF, worked out and rendered on request: it is a picture of the account on
 * the day it is asked for, so unlike an issued invoice it is never stored. The language is the one the customer's
 * documents are written in, the formats the company's.
 */
final readonly class PrintStatement
{
    public function __construct(
        private StatementOfAccount $statement,
        private CustomerRepository $customers,
        private EstablishmentRepository $establishments,
        private StatementTemplate $template,
        private PdfRenderer $renderer,
        private ReadSetting $settings,
    ) {
    }

    /**
     * @throws CustomerNotFound
     * @throws InvalidStatementPeriod
     * @throws PdfRenderingFailed
     */
    public function pdf(Company $company, Uuid $customerId, ?\DateTimeImmutable $from, ?\DateTimeImmutable $to): PrintedStatement
    {
        $statement = $this->statement->handle($company, $customerId, $from, $to);
        // A customer merged into another prints the statement of the customer kept.
        $customer = ($this->customers->ofIdInCompany($customerId, $company->getId()) ?? throw new CustomerNotFound())->standingFor();
        $context = new SettingContext($company, customerGroupId: $customer->standingFor()->getGroup()?->getId(), customerId: $customer->standingFor()->getId());
        $print = DocumentFormats::print($this->settings, $context, $company);
        $language = $this->settings->text($context, 'document.language');
        // A statement spans every establishment of the company, so it prints the main one, chosen as such, never by list order.
        $establishment = array_find($this->establishments->ofCompany($company->getId()), static fn (Establishment $e): bool => $e->isDefault())
            ?? throw new \LogicException('A company always has a main establishment.');

        return new PrintedStatement(
            \sprintf('statement-%s.pdf', str_replace('/', '-', $customer->getNumber())),
            $this->renderer->render($this->template->html(new StatementPage(
                $company,
                $statement,
                CustomerSnapshot::of($customer),
                SellerSnapshot::of($company, $establishment),
                $language,
                $print->dateFormat,
                $print->numberFormat,
                $print->design,
            ))),
        );
    }
}
