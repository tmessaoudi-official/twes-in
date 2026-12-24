<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Audit\Domain\Model\AuditLog;
use App\Files\Domain\Model\StoredFile;
use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Inbox\Domain\Model\InboxItem;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Invoices\Infrastructure\Scheduler\RemindLateInvoicesEveryHour;
use App\Module\Recurring\Infrastructure\Scheduler\RunRecurringInvoicesEveryHour;
use App\Module\RecurringExpenses\Infrastructure\Scheduler\RunRecurringExpensesEveryHour;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\RefusedFlush;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Response;

/**
 * An hourly pass runs every company in one process: what fails at one is said, and neither the work it left behind nor
 * the entity manager it closed reaches the companies after it.
 */
final class CompanyPassIsolationTest extends ApiTestCase
{
    /** @return iterable<string, array{0: class-string<RunRecurringInvoicesEveryHour|RunRecurringExpensesEveryHour|RemindLateInvoicesEveryHour>, 1: string, 2: string, 3: bool}> */
    public static function passes(): iterable
    {
        foreach (['its work left in the manager' => false, 'the manager closed' => true] as $how => $closing) {
            yield "recurring invoices, $how" => [RunRecurringInvoicesEveryHour::class, 'invoice.created', "SELECT COUNT(*) FROM invoice WHERE company_id = ? AND status = 'draft'", $closing];
            yield "recurring expenses, $how" => [RunRecurringExpensesEveryHour::class, 'expense.created', 'SELECT COUNT(*) FROM expense WHERE company_id = ? AND id NOT IN (SELECT model_expense_id FROM recurring_expense)', $closing];
            yield "reminders and their late fees, $how" => [RemindLateInvoicesEveryHour::class, 'invoice.created', "SELECT COUNT(*) FROM invoice WHERE company_id = ? AND status = 'draft'", $closing];
        }
    }

    /** @param class-string<RunRecurringInvoicesEveryHour|RunRecurringExpensesEveryHour|RemindLateInvoicesEveryHour> $task */
    #[DataProvider('passes')]
    public function testACompanyThatFailsLeavesTheOnesAfterItTheirPass(string $task, string $action, string $made, bool $closing): void
    {
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $first = $this->atWork('Atelier', RemindLateInvoicesEveryHour::class === $task);
        $second = $this->atWork('Boutique', RemindLateInvoicesEveryHour::class === $task);
        Clock::set(new MockClock(self::dayAsDate($first, 'today')->setTime(12, 0)));
        $refused = new RefusedFlush(static fn (AuditLog|StoredFile|InboxItem $entry): bool => $entry instanceof AuditLog && $action === $entry->getAction() && $entry->getCompanyId()?->equals($first->getId()), $closing);
        $this->em()->clear();

        $refused->during($this->em(), fn () => $this->pass($task)());

        self::assertSame([0, 1], [$this->made($made, $first), $this->made($made, $second)], 'the second company has its own');

        $this->pass($task)();

        self::assertSame([1, 1], [$this->made($made, $first), $this->made($made, $second)], 'and the first one its own at the next pass');
    }

    /**
     * One that keeps failing is tried first at every pass, as the oldest due: the ones after it, of the same company, have
     * theirs all the same.
     *
     * @param class-string<RunRecurringInvoicesEveryHour|RunRecurringExpensesEveryHour|RemindLateInvoicesEveryHour> $task
     */
    #[DataProvider('passes')]
    public function testAnItemThatFailsLeavesTheOnesAfterItAtItsCompanyTheirPass(string $task, string $action, string $made, bool $closing): void
    {
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $company = $this->atWork('Atelier', RemindLateInvoicesEveryHour::class === $task);
        $this->withWork($company, RemindLateInvoicesEveryHour::class === $task);
        Clock::set(new MockClock(self::dayAsDate($company, 'today')->setTime(12, 0)));
        $first = null;
        $refused = new RefusedFlush(static function (AuditLog|StoredFile|InboxItem $entry) use ($action, &$first): bool {
            if ($entry instanceof AuditLog && $action === $entry->getAction()) {
                $first ??= $entry->getId();
            }

            return $entry->getId() === $first;
        }, $closing);
        $this->em()->clear();

        $refused->during($this->em(), fn () => $this->pass($task)());

        self::assertNotNull($first, 'one was refused');
        self::assertSame(1, $this->made($made, $company), 'the one after it has its own');

        $this->pass($task)();

        self::assertSame(2, $this->made($made, $company), 'and the one refused its own at the next pass');
    }

    private function pass(string $task): callable
    {
        $pass = static::getContainer()->get($task);
        self::assertIsCallable($pass);

        return $pass;
    }

    private function made(string $query, Company $company): int
    {
        $made = $this->em()->getConnection()->fetchOne($query, [$company->getId()->toRfc4122()]);
        self::assertIsInt($made);

        return $made;
    }

    /**
     * A company with something for each pass to do today: a recurring expense, a recurring invoice, and, where `$late`,
     * an invoice eight days late with a fee to charge.
     */
    private function atWork(string $name, bool $late): Company
    {
        $company = $this->createCompany($name);
        static::getContainer()->get(ProvisionCompany::class)->handle($company);
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $customer = Customer::create($company, 'CLI-0001', self::aTunisianBusiness('Carthage Conseil'), null, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->flush();
        $email = strtolower($name).'@twes.local';
        $this->createUser($email, 'password-1234', $company);
        $this->login($email, 'password-1234');
        self::assertResponseIsSuccessful();

        return $this->withWork($company, $late);
    }

    /** Something more for each pass to do today, at the same company. */
    private function withWork(Company $company, bool $late): Company
    {
        $path = '/api/companies/'.$company->getId()->toRfc4122();
        $customerId = $this->em()->getConnection()->fetchOne('SELECT id::text FROM customer WHERE company_id = ?', [$company->getId()->toRfc4122()]);
        $weekly = ['unit' => 'week', 'every' => 1, 'startsOn' => self::dayOf($company), 'endsOn' => null];

        $this->postJson("$path/invoices", [
            'customerId' => $customerId, 'establishmentId' => null, 'supplyDate' => null, 'paymentTermsDays' => null,
            'customerReference' => null, 'notesPrinted' => null, 'notesInternal' => null, 'discountAmount' => null, 'documentTaxComponentIds' => [],
            'lines' => [['description' => 'Prestation', 'quantity' => '1', 'unitId' => $this->unitId($company), 'unitPriceNet' => '100', 'taxComponentIds' => []]],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $invoice = $this->stringAt($this->json(), 'id');
        $this->postJson("$path/invoices/$invoice/issue", null);
        self::assertResponseIsSuccessful();
        if ($late) {
            $this->pastFiscalGuard('places an issued invoice\'s due day in the past, where the reminders read it', 'UPDATE invoice SET due_date = :day WHERE id = :id', ['day' => self::dayOf($company, '-8 days'), 'id' => $invoice]);
            foreach (['late_fees.enabled' => true, 'late_fees.tiers' => '10'] as $key => $value) {
                static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($this->em()->find(Company::class, $company->getId())), $key, SettingLevel::Company, $value, null);
            }

            return $company;
        }
        $this->postJson("$path/recurring-invoices", ['modelInvoiceId' => $invoice, ...$weekly]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->postJson("$path/expenses", ['date' => self::dayOf($company), 'reference' => null, 'description' => 'Loyer', 'payee' => 'Bailleur', 'vendorId' => null, 'categoryId' => null, 'lines' => [['amountNet' => '100', 'taxComponentIds' => []]], 'printedTaxes' => [], 'notes' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $expense = $this->stringAt($this->json(), 'id');
        $this->postJson("$path/recurring-expenses", ['modelExpenseId' => $expense, 'variableAmount' => false, 'anchor' => null, 'monthDay' => null, 'ordinal' => null, 'weekday' => null, ...$weekly]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $company;
    }

    private function unitId(Company $company): string
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $company->getId());
        self::assertNotNull($unit);

        return $unit->getId()->toRfc4122();
    }
}
