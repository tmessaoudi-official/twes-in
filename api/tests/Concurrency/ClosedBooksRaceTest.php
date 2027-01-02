<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Module\Expenses\Application\ExpenseInput;
use App\Module\Expenses\Application\ManageExpenseCategories;
use App\Module\Expenses\Application\ManageExpenses;
use App\Module\Expenses\Domain\ValueObject\ExpenseDetails;
use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Infrastructure\Erasure\StockResetErasure;
use App\Module\Invoices\Application\Credit\ManageCustomerCredit;
use App\Module\Invoices\Application\InvoiceWorkflow;
use App\Module\Invoices\Application\Payment\ManagePayments;
use App\Module\Invoices\Domain\ValueObject\PaymentDetails;
use App\Shared\Application\Transactions;
use App\Shared\Domain\ValueObject\PaymentMethod;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Concurrency\Support\Outcome;
use App\Tests\Concurrency\Support\Race;
use App\Tests\Concurrency\Support\SaleRaceTestCase;
use App\Tests\Concurrency\Support\Signal;
use App\Tests\Concurrency\Support\Steps\WriteWhileTheBooksClose;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Books closed never open again, so nothing may land in them after: whatever dates a write is judged by the closing day
 * the company holds when it is written (`OpenBooks`), not by the one its request read on arriving.
 */
final class ClosedBooksRaceTest extends SaleRaceTestCase
{
    protected function saleWithoutStock(): string
    {
        return 'allow';
    }

    protected function onHand(): string
    {
        return '10';
    }

    /** @return iterable<string, array{string}> */
    public static function whatDatesAWrite(): iterable
    {
        foreach (['payment', 'payment taken off', 'credit', 'invoices cashed', 'credit spent', 'invoice issued', 'receipt cost', 'expense recorded', 'expense paid', 'stock reset undone'] as $write) {
            yield $write => [$write];
        }
    }

    #[DataProvider('whatDatesAWrite')]
    public function testNothingIsWrittenIntoBooksClosedSinceTheRequestArrived(string $write): void
    {
        // What is dated on its own day, never a day said, meets a closing only across midnight: the books close the next day.
        $midnight = \in_array($write, ['credit spent', 'invoice issued', 'receipt cost', 'stock reset undone'], true);
        $day = self::dayOf($this->company, $midnight ? 'today' : '-1 day');
        $written = match (true) {
            str_starts_with($write, 'expense') => $this->expense($day, 'expense paid' === $write),
            'receipt cost' === $write => $this->receipt(),
            'stock reset undone' === $write => $this->stockReset(),
            default => $this->invoice($write, $day),
        };
        $before = $this->books();

        $outcomes = Race::run(WriteWhileTheBooksClose::class, 2, ['company' => $this->company->getId()->toRfc4122(), 'signal' => Signal::draw(), 'day' => $day, 'write' => $write, 'midnight' => $midnight, ...$written]);

        $said = implode("\n", \array_map(static fn (Outcome $outcome): string => $outcome->describe(), $outcomes));
        self::assertSame(Outcome::OK, $outcomes[0]->kind, $said);
        self::assertSame($before, $this->books(), 'the closed books hold what they held: '.$said);
        // A receipt's cost and an erasure's undo say it in their own words, no day being chosen there.
        self::assertStringContainsString(match ($write) {
            'receipt cost' => 'The books are closed through',
            'stock reset undone' => 'is in closed books',
            default => 'PeriodClosed',
        }, $outcomes[1]->message, $said);
    }

    /** @return array<string, string> the expense, a draft or already in the books */
    private function expense(string $day, bool $recorded): array
    {
        $category = static::getContainer()->get(ManageExpenseCategories::class)->create($this->held(), 'Loyers', null, true, null)->getId();
        $manage = static::getContainer()->get(ManageExpenses::class);
        $id = $manage->create($this->held(), new ExpenseInput(new ExpenseDetails(new \DateTimeImmutable($day), 'Loyer'), [['amountNet' => '500', 'taxComponentIds' => []]], categoryId: $category), null)->getId();
        if ($recorded) {
            $manage->recordInBooks($this->held(), $id, null);
        }

        return ['of' => $id->toRfc4122(), 'amount' => '500.000'];
    }

    /** @return array<string, string> the goods the shop holds, come in today, their cost known */
    private function receipt(): array
    {
        $id = Rows::text($this->em()->getConnection()->fetchOne("SELECT id FROM stock_movement WHERE company_id = ? AND source_type = 'receipt'", [$this->company->getId()->toRfc4122()]));
        $receipt = static::getContainer()->get(KeepStock::class)->enterCost($this->held(), Uuid::fromString($id), '8', null, null);

        return ['of' => $id, 'amount' => $receipt->getUnitCost() ?? throw new \LogicException('no cost')];
    }

    /** @return array<string, string> the erasure that counted the shop's stock to zero today */
    private function stockReset(): array
    {
        $erasure = Uuid::v7();
        static::getContainer()->get(Transactions::class)->run(fn () => static::getContainer()->get(StockResetErasure::class)->erase($this->held(), $erasure, $erasure));

        return ['of' => $erasure->toRfc4122(), 'amount' => '0.000'];
    }

    /** @return array<string, string> an invoice issued before the day closed, paid already where the write needs it */
    private function invoice(string $write, string $day): array
    {
        $customer = $this->customer();
        $draft = $this->draft('invoices', $customer);
        if ('invoice issued' === $write) {
            return ['of' => $draft, 'amount' => '0.000'];
        }
        $this->moveClock('-3 days');
        static::getContainer()->get(InvoiceWorkflow::class)->issue($this->held(), Uuid::fromString($draft), null);
        $this->clockBack();
        $due = Rows::text($this->em()->getConnection()->fetchOne('SELECT amount_due FROM invoice WHERE id = ?', [$draft]));
        if ('payment' === $write || 'invoices cashed' === $write) {
            return ['of' => $draft, 'amount' => $due];
        }
        $payment = static::getContainer()->get(ManagePayments::class)->record($this->held(), Uuid::fromString($draft), new PaymentDetails(new \DateTimeImmutable($day), $due, PaymentMethod::Cash), null);
        if ('credit spent' === $write) {
            static::getContainer()->get(ManageCustomerCredit::class)->overpayment($this->held(), Uuid::fromString($draft), new PaymentDetails(new \DateTimeImmutable($day), '5.000', PaymentMethod::Cash), null);
            $draft = $this->draft('invoices', $customer);
            static::getContainer()->get(InvoiceWorkflow::class)->issue($this->held(), Uuid::fromString($draft), null);
        }

        return ['of' => $draft, 'amount' => '5.000', 'payment' => $payment->getId()->toRfc4122()];
    }

    /** @return array<string, mixed>|false what the company's books hold */
    private function books(): array|false
    {
        $id = $this->company->getId()->toRfc4122();

        return $this->em()->getConnection()->fetchAssociative(
            "SELECT (SELECT count(*) FROM payment p JOIN invoice i ON i.id = p.invoice_id WHERE i.company_id = :company) AS payments,
                    (SELECT count(*) FROM customer_credit_entry WHERE company_id = :company) AS credits,
                    (SELECT string_agg(status, ',' ORDER BY id) FROM invoice WHERE company_id = :company) AS invoices,
                    (SELECT string_agg(status, ',') FROM expense WHERE company_id = :company) AS expenses,
                    (SELECT string_agg(source_type || ' ' || COALESCE(unit_cost::text, '-'), ',' ORDER BY id) FROM stock_movement WHERE company_id = :company) AS stock",
            ['company' => $id],
        );
    }

    /** The company as this kernel reads it: a request since rebooted it, and the one set up is detached. */
    private function held(): Company
    {
        return $this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('no company');
    }
}
