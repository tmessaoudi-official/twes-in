<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Model\InvoiceLine;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Module\Invoices\Domain\ValueObject\InvoiceSearch;
use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Shared\Application\Transactions;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use Symfony\Component\Uid\Uuid;

final class InMemoryInvoices implements InvoiceRepository
{
    /** @var list<Invoice> */
    public array $invoices = [];

    /** When given, a lock is refused outside its transaction, as the database refuses one. */
    public ?Transactions $transactions = null;

    /**
     * What an unlocked read hands out instead of the stored invoice: a copy read before another request committed.
     * A locked read waits for that commit and reads the row as it stands, as `FOR UPDATE` with a refresh does.
     *
     * @var array<string, Invoice>
     */
    public array $staleReads = [];

    public function ofCompany(Uuid $companyId): array
    {
        $mine = array_values(array_filter($this->invoices, static fn (Invoice $i) => $i->getCompany()->getId()->equals($companyId)));
        usort($mine, static fn (Invoice $a, Invoice $b) => [$b->getCreatedAt(), $b->getId()->toRfc4122()] <=> [$a->getCreatedAt(), $a->getId()->toRfc4122()]);

        return $mine;
    }

    public function latestOfCompany(Uuid $companyId): ?Invoice
    {
        foreach ($this->ofCompany($companyId) as $invoice) {
            if (InvoiceType::Invoice === $invoice->getType() && InvoiceStatus::Cancelled !== $invoice->getStatus()) {
                return $invoice;
            }
        }

        return null;
    }

    /**
     * The page the database would answer is the database's own job — searching, narrowing and ordering are SQL here,
     * and a unit test that wants them tests the real repository. This one pages what it holds, so a caller reading a
     * page still reads rows, and says plainly that it ignores the rest.
     */
    public function search(Uuid $companyId, InvoiceSearch $search, PageRequest $page): Page
    {
        $mine = $this->ofCompany($companyId);

        return new Page(\array_slice($mine, $page->offset(), $page->size), \count($mine), $page);
    }

    public function statusCounts(Uuid $companyId, InvoiceSearch $search, \DateTimeImmutable $today): array
    {
        $counts = array_fill_keys([...\array_map(static fn (InvoiceStatus $status): string => $status->value, InvoiceStatus::cases()), 'overdue'], 0);
        $mine = $this->ofCompany($companyId);
        foreach ($mine as $invoice) {
            ++$counts[$invoice->getStatus()->value];
            $due = $invoice->getDueDate();
            if (InvoiceType::Invoice === $invoice->getType() && \in_array($invoice->getStatus(), [InvoiceStatus::Issued, InvoiceStatus::PartiallyPaid], true) && null !== $due && $due < $today) {
                ++$counts['overdue'];
            }
        }

        return ['all' => \count($mine), 'statuses' => $counts];
    }

    /** What is due is worked out from the payments in SQL: this one reads each late invoice's amount due as issued. */
    public function overdueOf(Uuid $companyId, Uuid $customerId, \DateTimeImmutable $today): array
    {
        $amount = Decimal::zero();
        $count = 0;
        $oldest = null;
        foreach ($this->ofCompany($companyId) as $invoice) {
            $due = $invoice->getDueDate();
            if ($invoice->getCustomer()->getId()->equals($customerId) && InvoiceType::Invoice === $invoice->getType() && \in_array($invoice->getStatus(), [InvoiceStatus::Issued, InvoiceStatus::PartiallyPaid], true) && null !== $due && $due < $today) {
                $figures = $invoice->getIssuedFigures();
                $amount = $amount->add(Decimal::of(null === $figures ? '0' : $figures->amountDue));
                ++$count;
                $oldest = null === $oldest ? $due : min($oldest, $due);
            }
        }

        return ['amount' => $amount->value, 'count' => $count, 'oldestDueDate' => $oldest];
    }

    /** As overdueOf: each late invoice's amount due as issued. */
    public function overdueRows(Uuid $companyId, \DateTimeImmutable $today): array
    {
        $rows = [];
        foreach ($this->ofCompany($companyId) as $invoice) {
            $due = $invoice->getDueDate();
            if (InvoiceType::Invoice === $invoice->getType() && \in_array($invoice->getStatus(), [InvoiceStatus::Issued, InvoiceStatus::PartiallyPaid], true) && null !== $due && $due < $today) {
                $figures = $invoice->getIssuedFigures();
                $rows[] = ['invoiceId' => $invoice->getId(), 'number' => $invoice->getNumber() ?? '', 'customerId' => $invoice->getCustomer()->getId(), 'customerName' => $invoice->getCustomer()->getProfile()->name, 'dueDate' => $due, 'amountDue' => null === $figures ? '0' : $figures->amountDue];
            }
        }
        usort($rows, static fn (array $a, array $b): int => $a['dueDate'] <=> $b['dueDate'] ?: strcmp($a['number'], $b['number']));

        return $rows;
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?Invoice
    {
        $stale = $this->staleReads[$id->toRfc4122()] ?? null;
        if (null !== $stale && $stale->getCompany()->getId()->equals($companyId)) {
            return $stale;
        }

        return $this->stored($id, $companyId);
    }

    public function ofIdsInCompany(array $ids, Uuid $companyId): array
    {
        return array_values(array_filter(\array_map(fn (Uuid $id): ?Invoice => $this->stored($id, $companyId), $ids)));
    }

    public function uncorrectedOfIdsInCompany(array $ids, Uuid $companyId): array
    {
        $uncorrected = [];
        foreach ($this->ofIdsInCompany($ids, $companyId) as $invoice) {
            if (InvoiceStatus::Cancelled !== $invoice->getStatus() && [] === $invoice->getCorrections()) {
                $uncorrected[$invoice->getId()->toRfc4122()] = $invoice->getNumber();
            }
        }

        return $uncorrected;
    }

    public function withCorrectionsOfIdsInCompany(array $ids, Uuid $companyId): array
    {
        return $this->ofIdsInCompany($ids, $companyId);
    }

    private function stored(Uuid $id, Uuid $companyId): ?Invoice
    {
        foreach ($this->ofCompany($companyId) as $invoice) {
            if ($invoice->getId()->equals($id)) {
                return $invoice;
            }
        }

        return null;
    }

    public function numberedWithoutPdf(Uuid $companyId, int $limit): array
    {
        $found = array_filter(
            $this->invoices,
            static fn (Invoice $invoice): bool => $invoice->getCompany()->getId()->equals($companyId) && null !== $invoice->getNumber() && null === $invoice->getPdfFile(),
        );

        return \array_slice(array_values(\array_map(static fn (Invoice $invoice): array => ['id' => $invoice->getId(), 'number' => (string) $invoice->getNumber()], $found)), 0, $limit);
    }

    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?Invoice
    {
        if (null !== $this->transactions && !$this->transactions->active()) {
            throw new \LogicException('An invoice is locked inside a transaction.');
        }

        return $this->stored($id, $companyId);
    }

    public function ofLineIdsInCompany(array $lineIds, Uuid $companyId, bool $locked): array
    {
        if ($locked && null !== $this->transactions && !$this->transactions->active()) {
            throw new \LogicException('An invoice is locked inside a transaction.');
        }
        $wanted = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $lineIds);
        $holding = array_values(array_filter($this->ofCompany($companyId), static fn (Invoice $invoice): bool => [] !== array_filter($invoice->getLines(), static fn (InvoiceLine $line): bool => \in_array($line->getId()->toRfc4122(), $wanted, true))));
        usort($holding, static fn (Invoice $a, Invoice $b): int => $a->getId()->toRfc4122() <=> $b->getId()->toRfc4122());

        return $holding;
    }

    public function carryingDeliveryNoteLines(Uuid $companyId, array $deliveryNoteLineIds): array
    {
        $wanted = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $deliveryNoteLineIds);

        return array_values(array_filter($this->ofCompany($companyId), static fn (Invoice $invoice): bool => InvoiceType::Invoice === $invoice->getType()
            && InvoiceStatus::Cancelled !== $invoice->getStatus()
            && [] !== array_filter($invoice->getLines(), static fn (InvoiceLine $line): bool => \in_array($line->getSourceDeliveryNoteLineId()?->toRfc4122(), $wanted, true))));
    }

    public function idsSharingGoods(Uuid $companyId, Uuid $invoiceId): array
    {
        $sharing = [$invoiceId->toRfc4122() => true];
        do {
            $before = \count($sharing);
            $lineIds = $leftWith = [];
            foreach ($this->ofCompany($companyId) as $invoice) {
                foreach (isset($sharing[$invoice->getId()->toRfc4122()]) ? $invoice->getLines() : [] as $line) {
                    $lineIds[] = $line->getId()->toRfc4122();
                    $leftWith[] = $line->getLeftWithLineId()?->toRfc4122();
                }
            }
            foreach ($this->ofCompany($companyId) as $invoice) {
                foreach ($invoice->getStatus()->isIssued() ? $invoice->getLines() : [] as $line) {
                    if (\in_array($line->getId()->toRfc4122(), $leftWith, true) || \in_array($line->getLeftWithLineId()?->toRfc4122(), $lineIds, true)) {
                        $sharing[$invoice->getId()->toRfc4122()] = true;
                    }
                }
            }
        } while (\count($sharing) > $before);
        unset($sharing[$invoiceId->toRfc4122()]);
        ksort($sharing);

        return \array_map(Uuid::fromString(...), array_keys($sharing));
    }

    public function invoicedQuantities(Uuid $companyId, array $deliveryNoteLineIds, bool $issuedOnly = false, ?Uuid $except = null): array
    {
        $wanted = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $deliveryNoteLineIds);
        $excluded = $issuedOnly ? [InvoiceStatus::Cancelled, InvoiceStatus::Draft] : [InvoiceStatus::Cancelled];
        $quantities = [];
        foreach ($this->ofCompany($companyId) as $invoice) {
            if (InvoiceType::Invoice !== $invoice->getType() || \in_array($invoice->getStatus(), $excluded, true) || (null !== $except && $invoice->getId()->equals($except))) {
                continue;
            }
            foreach ($invoice->takenOfDeliveryNotes() as $source => $taken) {
                if (\in_array($source, $wanted, true)) {
                    $quantities[$source] = (string) Decimal::of($quantities[$source] ?? '0')->add(Decimal::of($taken['quantity']));
                }
            }
        }

        return $quantities;
    }

    public function givingBack(Uuid $companyId, Uuid $depositId): array
    {
        return array_values(array_filter($this->ofCompany($companyId), static fn (Invoice $invoice): bool => InvoiceType::Invoice === $invoice->getType()
            && $invoice->stillGivesBack($depositId)));
    }

    public function issuedOfQuotes(Uuid $companyId, array $quoteIds): array
    {
        $wanted = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $quoteIds);

        return array_values(array_filter($this->ofCompany($companyId), static fn (Invoice $invoice): bool => InvoiceType::Invoice === $invoice->getType()
            && !$invoice->isDeposit() && $invoice->getStatus()->isIssued() && \in_array($invoice->getQuoteId()?->toRfc4122(), $wanted, true)));
    }

    public function depositsOfQuotes(Uuid $companyId, array $quoteIds): array
    {
        $wanted = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $quoteIds);

        return array_values(array_filter($this->ofCompany($companyId), static fn (Invoice $invoice): bool => $invoice->isDeposit() && \in_array($invoice->getQuoteId()?->toRfc4122(), $wanted, true)));
    }

    public function numberTaken(Uuid $companyId, InvoiceType $type, string $number): bool
    {
        return [] !== array_filter($this->ofCompany($companyId), static fn (Invoice $invoice): bool => $invoice->getType() === $type && $invoice->getNumber() === $number);
    }

    public function save(Invoice $invoice): void
    {
        if (!\in_array($invoice, $this->invoices, true)) {
            $this->invoices[] = $invoice;
        }
    }
}
