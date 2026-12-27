<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Expenses\Application\ManageExpenses;
use App\Module\Inventory\Application\ReceiptCost\CorrectReceiptCost;
use App\Module\Inventory\Infrastructure\Erasure\StockResetErasure;
use App\Module\Invoices\Application\Bulk\CashInvoicesInBulk;
use App\Module\Invoices\Application\Credit\ManageCustomerCredit;
use App\Module\Invoices\Application\InvoiceWorkflow;
use App\Module\Invoices\Application\Payment\ManagePayments;
use App\Module\Invoices\Domain\ValueObject\PaymentDetails;
use App\Shared\Application\Transactions;
use App\Shared\Domain\ValueObject\PaymentMethod;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Application\Closing\ClosePeriod;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 1 has read the company while its books were open, as a request reads it on arriving, then waits; racer 0 closes the
 * books through `day` and commits; racer 1 then writes what `write` names, dated on that day.
 */
final class WriteWhileTheBooksClose implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $connection = $container->get('doctrine.dbal.default_connection');
        $read = Rows::int($arguments['signal'] ?? null);
        $closed = $read + 1;
        $day = new \DateTimeImmutable(Rows::text($arguments['day'] ?? null));
        if (0 === $index) {
            Signal::await($connection, $read);
            if (true === ($arguments['midnight'] ?? null)) {
                Clock::set(new MockClock(Clock::get()->now()->modify('+1 day')));
            }
            $container->get(ClosePeriod::class)->handle(RacerContext::company($container, $arguments), $day, null);
            Signal::raise($connection, $closed);
            Signal::awaitLowered($connection, $read);

            return null;
        }
        $company = RacerContext::company($container, $arguments);
        $company->assertOpenOn($day);
        Signal::raise($connection, $read);
        Signal::await($connection, $closed);
        self::write($container, $company, $day, $arguments);

        return null;
    }

    /** @param array<string, mixed> $arguments */
    private static function write(TestContainer $container, Company $company, \DateTimeImmutable $day, array $arguments): void
    {
        $of = Uuid::fromString(Rows::text($arguments['of'] ?? null));
        $amount = Rows::text($arguments['amount'] ?? null);
        match ($arguments['write'] ?? null) {
            'payment' => $container->get(ManagePayments::class)->record($company, $of, new PaymentDetails($day, $amount, PaymentMethod::Cash), null),
            'payment taken off' => $container->get(ManagePayments::class)->delete($company, $of, Uuid::fromString(Rows::text($arguments['payment'] ?? null)), null),
            'credit' => $container->get(ManageCustomerCredit::class)->overpayment($company, $of, new PaymentDetails($day, $amount, PaymentMethod::Cash), null),
            'invoices cashed' => $container->get(CashInvoicesInBulk::class)->cash($company, [['id' => $of, 'amount' => $amount]], PaymentMethod::Cash, $day, null, null),
            'credit spent' => $container->get(ManageCustomerCredit::class)->apply($company, $of, $amount, null),
            'invoice issued' => $container->get(InvoiceWorkflow::class)->issue($company, $of, null),
            'expense recorded' => $container->get(ManageExpenses::class)->recordInBooks($company, $of, null),
            'expense paid' => $container->get(ManageExpenses::class)->pay($company, $of, PaymentMethod::Cash, $day, null),
            'receipt cost' => $container->get(CorrectReceiptCost::class)->handle($company, $of, '9', $amount, null, null),
            'stock reset undone' => $container->get(Transactions::class)->run(static fn () => $container->get(StockResetErasure::class)->undo($company, $of, $of)),
            default => throw new \LogicException('The race names nothing this step writes.'),
        };
    }
}
