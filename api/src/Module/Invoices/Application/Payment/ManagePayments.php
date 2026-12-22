<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application\Payment;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Fiscal\Application\CurrencyScales;
use App\Module\Invoices\Application\Credit\ManageCustomerCredit;
use App\Module\Invoices\Application\InvoiceNotFound;
use App\Module\Invoices\Application\ManageInvoices;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Domain\Exception\InvoiceTransitionRefused;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Model\Payment;
use App\Module\Invoices\Domain\Repository\CustomerCreditRepository;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Module\Invoices\Domain\Repository\PaymentInstrumentRepository;
use App\Module\Invoices\Domain\ValueObject\PaymentDetails;
use App\Shared\Application\Effect;
use App\Shared\Application\Effects;
use App\Shared\Application\Transactions;
use App\Tenancy\Application\Closing\OpenBooks;
use App\Tenancy\Domain\Model\Company;
use BcMath\Number;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Payments recorded on an issued invoice and deleted from it (docs/SPEC.md § 7, 2026-09-14), each in a transaction that
 * holds the invoice's row: two payments recorded at once never both fit what was due before either. Both are audited
 * on the invoice. Deleting a payment that applied the customer's credit (ManageCustomerCredit) gives the credit back.
 */
final readonly class ManagePayments implements DeclaresAuditActions
{
    public const string RECORDED = 'payment.recorded';
    public const string DELETED = 'payment.deleted';
    /** A payment made of the customer's credit was deleted: the credit is the customer's again, said to whoever deleted it. */
    public const string CREDIT_GIVEN_BACK = 'invoice.credit_given_back';

    public function __construct(
        private InvoiceRepository $invoices,
        private CustomerCreditRepository $credits,
        private Transactions $transactions,
        private CurrencyScales $scales,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private OpenBooks $books,
        private ?PaymentInstrumentRepository $instruments = null,
        private ?Effects $effects = null,
    ) {
    }

    /**
     * @throws InvoiceNotFound
     * @throws InvoiceTransitionRefused when the invoice is not issued
     * @throws InvalidInvoice           when the amount or the day does not fit the invoice
     */
    public function record(Company $company, Uuid $invoiceId, PaymentDetails $details, ?Uuid $actorUserId): Payment
    {
        return $this->transactions->run(function () use ($company, $invoiceId, $details, $actorUserId): Payment {
            $invoice = $this->invoices->lockedOfIdInCompany($invoiceId, $company->getId()) ?? throw new InvoiceNotFound();
            $this->books->admit($company, $details->date);
            $now = $this->clock->now();
            $today = $now->setTimezone(new \DateTimeZone($company->getTimezone()));
            $payment = $invoice->recordPayment($details, $today, $this->scales->of($company->getCurrency()), $actorUserId, $now);
            $this->invoices->save($invoice);
            $this->trail($company, $invoice, self::RECORDED, $payment, $actorUserId);

            return $payment;
        });
    }

    /**
     * @throws InvoiceNotFound
     * @throws PaymentNotFound
     */
    public function delete(Company $company, Uuid $invoiceId, Uuid $paymentId, ?Uuid $actorUserId): void
    {
        $this->transactions->run(function () use ($company, $invoiceId, $paymentId, $actorUserId): void {
            $invoice = $this->invoices->lockedOfIdInCompany($invoiceId, $company->getId()) ?? throw new InvoiceNotFound();
            $payment = $invoice->payment($paymentId) ?? throw new PaymentNotFound();
            // A payment of a closed period stays in it: taking it out would change books already closed.
            $this->books->admit($company, $payment->getDate());
            // The money a credit note gave back was paid: taking the payment away would count it twice.
            if ($this->credits->hasGivenBack($company->getId(), $invoice->getId())) {
                throw new InvoiceTransitionRefused(\sprintf('The invoice %s gave money back through a credit note: its payments are kept.', $invoice->getNumber() ?? $invoice->getId()->toRfc4122()), 'payment_kept_credited', ['reference' => $invoice->getNumber() ?? $invoice->getId()->toRfc4122()]);
            }
            // A cashed cheque is the proof the money came: its payment is kept, or the instrument would say cashed for nothing.
            if (null !== $this->instruments?->cashedByPayment($company->getId(), $paymentId)) {
                throw new InvoiceTransitionRefused(\sprintf('The payment cashed a cheque or traite of the invoice %s: it is kept.', $invoice->getNumber() ?? $invoice->getId()->toRfc4122()), 'payment_kept_cashed', ['reference' => $invoice->getNumber() ?? $invoice->getId()->toRfc4122()]);
            }
            $invoice->removePayment($payment, $this->clock->now());
            $this->invoices->save($invoice);
            // A payment made of the customer's credit gives it back when it is deleted.
            $applied = $this->credits->appliedByPayment($company->getId(), $paymentId);
            if (null !== $applied) {
                $this->credits->remove($applied);
                // What the payment spent of the credit, signed as spent: it comes back to the balance whole.
                $spent = $applied->getAmount();
                $spent = is_numeric($spent) ? $spent : throw new \LogicException('A credit entry\'s amount is a number.');
                $this->effects?->said(new Effect(self::CREDIT_GIVEN_BACK, $invoice->getId(), ['amount' => new Number('0.000')->sub($spent)->value]));
            }
            $this->trail($company, $invoice, self::DELETED, $payment, $actorUserId);
        });
    }

    private function trail(Company $company, Invoice $invoice, string $action, Payment $payment, ?Uuid $actorUserId): void
    {
        $this->audit->record(new AuditEntry(ManageInvoices::ENTITY_TYPE, $invoice->getId(), $action, $actorUserId, [
            'paymentId' => $payment->getId()->toRfc4122(),
            'date' => $payment->getDate()->format('Y-m-d'),
            'amount' => $payment->getAmount(),
            'method' => $payment->getMethod()->value,
        ], $company->getId()));
    }

    public function auditActions(): array
    {
        return [
            self::DELETED => new Recorded(ManageInvoices::ENTITY_TYPE, AuditScope::Company),
            self::RECORDED => new Recorded(ManageInvoices::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
