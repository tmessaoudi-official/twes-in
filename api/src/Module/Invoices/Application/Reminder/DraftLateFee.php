<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application\Reminder;

use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Application\Regime\ExcludedTaxFamilies;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Invoices\Application\ManageInvoices;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Module\Invoices\Domain\ValueObject\InvoiceHeader;
use App\Module\Invoices\Domain\ValueObject\InvoiceLineDetails;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * The late fee a reminder stage charges (MON-15, CLI-14), drafted as an invoice of its own for the late invoice's
 * customer, from its establishment: the issued invoice is never touched, and the draft is never issued here, so a person
 * sees the fee before it becomes a document. The line carries the taxes the company named for it (`late_fees.line_taxes`,
 * none by default, since no tax on a late fee is sourced here) that the customer's regime charges, as any line's are
 * filtered; the document carries what any of the customer's documents carries. A fee the company charges that cannot be
 * drafted (its unit gone, a named tax retired since, the draft refused) is said by `LateFeeNotDrafted`, never dropped.
 * Drafting goes through ManageInvoices, which audits it.
 */
final readonly class DraftLateFee
{
    /** The unit a fee counts in: one. */
    private const string ONE = 'C62';

    public function __construct(
        private ReadSetting $settings,
        private InvoiceRepository $invoices,
        private UnitRepository $units,
        private ManageInvoices $manage,
        private LateFeeWording $wording,
        private CurrencyScales $scales,
        private TaxComponentRepository $taxes,
        private ExcludedTaxFamilies $excluded,
    ) {
    }

    /**
     * Drafts the fee the stage charges, if the company charges one there.
     *
     * @return array{invoiceId: Uuid, fee: string}|null null where nothing is charged at this stage
     *
     * @throws LateFeeNotDrafted where a fee is charged but could not be drafted
     */
    public function handle(Company $company, Uuid $lateInvoiceId, int $stage, int $daysLate, string $amountDue): ?array
    {
        $late = $this->invoices->ofIdInCompany($lateInvoiceId, $company->getId());
        if (null === $late) {
            return null;
        }
        // The settings of a customer merged into another went to the customer kept, whom the fee is drafted for.
        $customer = $late->getCustomer()->standingFor();
        // Whether to charge is the customer's, its group's or the company's, as whether to remind is; the tiers and the
        // line's taxes are the company's alone.
        if (true !== $this->settings->value(new SettingContext($company, customerGroupId: $customer->standingFor()->getGroup()?->getId(), customerId: $customer->standingFor()->getId()), LateFeeSettings::ENABLED)) {
            return null;
        }
        $context = new SettingContext($company);
        $tiers = $this->settings->value($context, LateFeeSettings::TIERS);
        $fee = LateFeeSettings::feeFor(\is_string($tiers) ? $tiers : '', $stage, $amountDue, $this->scales->of($company->getCurrency()));
        if (null === $fee) {
            return null;
        }
        $unit = $this->units->ofCodeInCompany(self::ONE, $company->getId()) ?? throw new LateFeeNotDrafted(LateFeeNotDrafted::UNIT_MISSING, self::ONE, $fee);
        $taxes = $this->lineTaxes($company, $customer, $this->settings->value($context, LateFeeSettings::LINE_TAXES), $fee);
        $language = $this->settings->text(new SettingContext($company, customerGroupId: $customer->standingFor()->getGroup()?->getId(), customerId: $customer->standingFor()->getId()), 'document.language');
        $description = $this->wording->lateFeeLine($company, $language, $late->getNumber() ?? '', $stage, $daysLate);

        try {
            $line = new InvoiceLineDetails(null, $description, '1', $unit, $fee, null, $taxes);
            $draft = $this->manage->createFromLines(
                $company,
                $late->getEstablishment(),
                $customer,
                new InvoiceHeader(),
                [$line],
                ['lateFeeOfInvoiceId' => $lateInvoiceId->toRfc4122(), 'stage' => $stage],
                null,
            );
        } catch (InvalidInvoice $refused) {
            throw new LateFeeNotDrafted(LateFeeNotDrafted::REFUSED, $refused->reason ?? $refused->field, $fee);
        }

        return ['invoiceId' => $draft->getId(), 'fee' => $fee];
    }

    /**
     * The company's taxes named for the fee, less those the customer's regime does not charge. A code whose tax is gone or
     * retired since the save stops the fee rather than drafting it under-taxed.
     *
     * @return list<TaxComponent>
     *
     * @throws LateFeeNotDrafted
     */
    private function lineTaxes(Company $company, Customer $customer, mixed $codes, string $fee): array
    {
        $taxes = [];
        // count: a setting's value, each of its codes checked and named once when it was saved
        foreach (\is_array($codes) ? $codes : [] as $code) {
            if (!\is_string($code)) {
                continue;
            }
            $tax = $this->taxes->ofCodeInCompany($code, $company->getId());
            if (null === $tax || !$tax->isActive()) {
                throw new LateFeeNotDrafted(LateFeeNotDrafted::TAX_RETIRED, $code, $fee);
            }
            if (null === $this->excluded->regimeLeavingOut($company, $customer->getTaxRegime(), $tax->getFamily())) {
                $taxes[] = $tax;
            }
        }

        return $taxes;
    }
}
