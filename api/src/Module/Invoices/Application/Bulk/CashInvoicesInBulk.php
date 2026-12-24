<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application\Bulk;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Module\Invoices\Application\Payment\ManagePayments;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Module\Invoices\Domain\ValueObject\PaymentDetails;
use App\Shared\Application\Transactions;
use App\Shared\Domain\ValueObject\PaymentMethod;
use App\Tenancy\Application\Closing\OpenBooks;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * « Encaisser » on a list's selection: each invoice paid for all it still owes, by one method on one day, in one
 * transaction. What is sent is the preview the person confirmed, row by row; it is checked again with every invoice
 * held, and when it no longer matches, an invoice paid or credited since, an amount that moved, a row more or less,
 * nothing is recorded. Each payment is then recorded as one recorded alone would be, audited on its invoice.
 */
final readonly class CashInvoicesInBulk
{
    public function __construct(
        private InvoiceRepository $invoices,
        private CheckInvoicesInBulk $check,
        private ManagePayments $payments,
        private Transactions $transactions,
        private OpenBooks $books,
    ) {
    }

    /**
     * @param list<array{id: Uuid, amount: string}> $rows the preview's included rows, in its order
     *
     * @return string the total recorded, with three decimals
     *
     * @throws BulkChanged    when the rows are not what the check would include now
     * @throws InvalidInvoice as the check, on no row or too many, or a day after today
     */
    public function cash(Company $company, array $rows, PaymentMethod $method, \DateTimeImmutable $day, ?string $reference, ?Uuid $actorUserId): string
    {
        return $this->transactions->run(function () use ($company, $rows, $method, $day, $reference, $actorUserId): string {
            $ids = array_column($rows, 'id');
            // Held in one order whoever cashes, so two people cashing overlapping selections wait rather than deadlock.
            $held = $ids;
            usort($held, static fn (Uuid $a, Uuid $b): int => strcmp($a->toRfc4122(), $b->toRfc4122()));
            foreach ($held as $id) {
                $this->invoices->lockedOfIdInCompany($id, $company->getId());
            }
            $this->books->admit($company, $day);

            $now = $this->check->check($company, BulkAction::Pay, $ids, day: $day);
            foreach ($rows as $index => $row) {
                $this->expect($row, $now[$index] ?? null);
            }

            $total = Decimal::zero();
            foreach ($rows as $row) {
                $this->payments->record($company, $row['id'], new PaymentDetails($day, $row['amount'], $method, $reference), $actorUserId);
                $total = $total->add(Decimal::of($row['amount']));
            }

            return Decimal::format($total, 3);
        });
    }

    /**
     * A row holds while its invoice would still be paid, for the amount the person saw.
     *
     * @param array{id: Uuid, amount: string} $sent
     *
     * @throws BulkChanged naming the invoice and what became of it
     */
    private function expect(array $sent, ?BulkCheckRow $now): void
    {
        // One id sent twice is one row of the check: what follows it stands beside another's.
        $same = null !== $now && $now->id->equals($sent['id']);
        if ($same && $now->included() && $now->amount === $sent['amount']) {
            return;
        }
        $reference = $same ? $now->invoice?->getNumber() : null;
        if (null === $reference) {
            throw new BulkChanged('An invoice sent is not one to cash.', 'bulk_not_payable');
        }
        if (BulkCheckRow::PAID === $now->skipped) {
            throw new BulkChanged(\sprintf('The invoice %s was settled since it was checked.', $reference), 'bulk_paid_since', ['reference' => $reference]);
        }
        if (BulkCheckRow::INSTRUMENT_HELD === $now->skipped) {
            throw new BulkChanged(\sprintf('A cheque or a draft was taken for the invoice %s since it was checked.', $reference), 'bulk_instrument_held', ['reference' => $reference]);
        }
        if (null === $now->amount) {
            throw new BulkChanged(\sprintf('The invoice %s is not one to cash.', $reference), 'bulk_not_payable');
        }
        throw new BulkChanged(\sprintf('The invoice %s owes %s now.', $reference, $now->amount), 'bulk_due_changed', ['reference' => $reference, 'amount' => $now->amount]);
    }
}
