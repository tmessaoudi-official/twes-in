<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application\Credit;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Module\Customers\Application\CustomerNotFound;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\Repository\CustomerRepository;
use App\Module\Invoices\Application\InvoiceNotFound;
use App\Module\Invoices\Application\ManageInvoices;
use App\Module\Invoices\Application\Payment\ManagePayments;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Domain\Exception\InvoiceTransitionRefused;
use App\Module\Invoices\Domain\Model\CustomerCreditEntry;
use App\Module\Invoices\Domain\Model\Payment;
use App\Module\Invoices\Domain\Repository\CustomerCreditRepository;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Module\Invoices\Domain\ValueObject\PaymentDetails;
use App\Shared\Application\Transactions;
use App\Shared\Domain\ValueObject\PaymentMethod;
use App\Tenancy\Application\Closing\OpenBooks;
use App\Tenancy\Domain\Model\Company;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A customer's credit balance (docs/SPEC.md § 7): money paid beyond an invoice is kept for them, and applied to an
 * invoice later as an ordinary payment. Applying it runs in a transaction that holds the customer's row, so two
 * applications at once never both fit the balance before either; an overpayment only adds to the balance, so it holds
 * nothing. Both are audited on the customer.
 */
final readonly class ManageCustomerCredit implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'customer';
    public const string OVERPAID = 'customer.credit_overpaid';
    public const string APPLIED = 'customer.credit_applied';
    /** What a payment made of credit says as its reference. */
    public const string PAYMENT_REFERENCE = 'credit_balance';

    public function __construct(
        private CustomerCreditRepository $credits,
        private CustomerRepository $customers,
        private InvoiceRepository $invoices,
        private Transactions $transactions,
        private CurrencyScales $scales,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private OpenBooks $books,
    ) {
    }

    /** What the customer has to their credit, three decimals. */
    public function balance(Company $company, Uuid $customerId): string
    {
        $this->customer($company, $customerId);

        return $this->credits->balance($company->getId(), $customerId);
    }

    /**
     * @return list<CustomerCreditEntry>
     *
     * @throws CustomerNotFound
     */
    public function entries(Company $company, Uuid $customerId): array
    {
        $this->customer($company, $customerId);

        return $this->credits->entries($company->getId(), $customerId);
    }

    /**
     * Money the customer paid beyond an issued invoice with nothing left due, a « trop-perçu », kept to their credit and
     * naming that invoice. An advance before any invoice is not this: it takes a deposit invoice (docs/fiscal § 2b).
     *
     * @throws InvoiceNotFound
     * @throws InvoiceTransitionRefused when the invoice is not issued, or something is still due on it
     * @throws InvalidInvoice           on `amount` or `date`
     */
    public function overpayment(Company $company, Uuid $invoiceId, PaymentDetails $details, ?Uuid $actorUserId): CustomerCreditEntry
    {
        return $this->transactions->run(function () use ($company, $invoiceId, $details, $actorUserId): CustomerCreditEntry {
            $invoice = $this->invoices->ofIdInCompany($invoiceId, $company->getId()) ?? throw new InvoiceNotFound();
            $this->books->admit($company, $details->date);
            $customer = $this->customer($company, $invoice->getCustomer()->getId());
            $now = $this->clock->now();
            $today = $now->setTimezone(new \DateTimeZone($company->getTimezone()));
            $scale = $this->scales->of($company->getCurrency());
            $amount = Decimal::of($details->amount);
            if (0 !== Decimal::round($amount, $scale)->compare($amount)) {
                throw new InvalidInvoice('amount', \sprintf('The currency %s has %d decimals.', $company->getCurrency(), $scale), 'invalid_amount', ['decimals' => $scale]);
            }
            if ($details->date->format('Y-m-d') > $today->format('Y-m-d')) {
                throw new InvalidInvoice('date', \sprintf('Money is received today at the latest, %s.', $today->format('Y-m-d')), 'after_today');
            }
            $invoice->assertPaidBeyond($details->date);

            $entry = CustomerCreditEntry::overpayment($invoice, $details, $actorUserId, $now);
            $this->credits->save($entry);
            $this->audit->record(new AuditEntry(self::ENTITY_TYPE, $customer->getId(), self::OVERPAID, $actorUserId, ['amount' => $entry->getAmount(), 'date' => $details->date->format('Y-m-d'), 'invoiceId' => $invoice->getId()->toRfc4122()], $company->getId()));

            return $entry;
        });
    }

    /**
     * Pays `$amount` of an invoice from what the customer has to their credit: an ordinary payment on the invoice, dated
     * today, and the same amount off the balance.
     *
     * @throws InvoiceNotFound
     * @throws InvoiceTransitionRefused when the invoice is not issued
     * @throws InvalidInvoice           on `amount`: more than is due, more than is to the customer's credit, or not an amount
     */
    public function apply(Company $company, Uuid $invoiceId, ?string $amount, ?Uuid $actorUserId): Payment
    {
        return $this->transactions->run(function () use ($company, $invoiceId, $amount, $actorUserId): Payment {
            $invoice = $this->invoices->lockedOfIdInCompany($invoiceId, $company->getId()) ?? throw new InvoiceNotFound();
            $customer = $invoice->getCustomer();
            $now = $this->clock->now();
            $today = $now->setTimezone(new \DateTimeZone($company->getTimezone()));
            $this->books->admit($company, $today);
            $balance = Decimal::of($this->credits->lockedBalance($company->getId(), $customer->getId()));
            if (null === $amount) {
                // As much as fits: what is due, or the whole balance when that is less.
                $due = Decimal::of($invoice->getIssuedFigures()->amountDue ?? '0');
                $amount = Decimal::format($due->compare($balance) < 0 ? $due : $balance, $this->scales->of($company->getCurrency()));
                if (Decimal::of($amount)->compare(0) <= 0) {
                    throw new InvalidInvoice('amount', 'There is nothing to apply: no credit, or nothing due.', 'nothing_to_apply');
                }
            }
            $details = new PaymentDetails($today, $amount, PaymentMethod::Other, self::PAYMENT_REFERENCE);
            if (Decimal::of($details->amount)->compare($balance) > 0) {
                throw new InvalidInvoice('amount', \sprintf('Only %s is to the customer\'s credit.', Decimal::format($balance, 3)), 'above_credit', ['amount' => Decimal::format($balance, 3)]);
            }

            $payment = $invoice->recordPayment($details, $today, $this->scales->of($company->getCurrency()), $actorUserId, $now);
            $this->invoices->save($invoice);
            $this->credits->save(CustomerCreditEntry::applied($customer, $payment, $actorUserId, $now));
            $this->audit->record(new AuditEntry(ManageInvoices::ENTITY_TYPE, $invoice->getId(), ManagePayments::RECORDED, $actorUserId, [
                'paymentId' => $payment->getId()->toRfc4122(),
                'date' => $payment->getDate()->format('Y-m-d'),
                'amount' => $payment->getAmount(),
                'method' => $payment->getMethod()->value,
            ], $company->getId()));
            $this->audit->record(new AuditEntry(self::ENTITY_TYPE, $customer->getId(), self::APPLIED, $actorUserId, ['amount' => $payment->getAmount(), 'invoiceId' => $invoice->getId()->toRfc4122()], $company->getId()));

            return $payment;
        });
    }

    /** @throws CustomerNotFound */
    private function customer(Company $company, Uuid $customerId): Customer
    {
        return $this->customers->ofIdInCompany($customerId, $company->getId()) ?? throw new CustomerNotFound();
    }

    public function auditActions(): array
    {
        return [
            self::APPLIED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::OVERPAID => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            ManagePayments::RECORDED => new Recorded(ManageInvoices::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
