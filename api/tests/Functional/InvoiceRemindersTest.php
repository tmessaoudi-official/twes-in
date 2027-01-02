<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Fiscal\Application\Company\ProvisionCompany;
use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\Model\CustomerGroup;
use App\Module\Invoices\Application\Reminder\RemindLateInvoices;
use App\Settings\Application\ChangeSettings;
use App\Settings\Application\SettingContext;
use App\Settings\Domain\ValueObject\SettingLevel;
use App\Shared\Application\RealtimePublisher;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Support\RecordingRealtimePublisher;
use App\Texts\Domain\Model\TextOverride;
use App\Texts\Domain\ValueObject\TextAddress;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * Staged reminders (DOC-20, MON-16): once an invoice is late by a stage of the company's calendar, at or after the
 * company's hour, the stage is recorded once and the people who issue invoices are told it is time to remind the
 * customer. Nothing is sent to the customer yet: the stage is reached, not sent.
 */
final class InvoiceRemindersTest extends ApiTestCase
{
    private Company $company;
    private string $customerId;
    private string $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany('Acme');
        static::getContainer()->get(ProvisionCompany::class)->handle($this->company);
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $this->customerId = $this->customer('CLI-0001', 'Carthage Conseil')->getId()->toRfc4122();
        $this->userId = $this->createUser('sales@twes.local', 'password-1234', $this->company, ['customer.read', 'invoice.read', 'invoice.write', 'invoice.issue', 'payment.write'], 'member')->getId()->toRfc4122();
        $this->createUser('reader@twes.local', 'password-1234', $this->company, ['invoice.read'], 'reader');
        $this->login('sales@twes.local', 'password-1234');
        self::assertResponseIsSuccessful();
    }

    public function testAStageIsRecordedOnceAtTheCompanysHourAndTheIssuersAreTold(): void
    {
        $invoice = $this->issue('100');
        $this->dueDaysAgo($invoice, 7);

        $this->runAt('08:30');
        self::assertSame([], $this->reminders(), 'before the company\'s hour (9 by default), nothing yet of the stage reached today');

        $this->runAt('09:05');
        self::assertSame([[$invoice, 1, 7]], $this->reminders(), '7 days late reaches the first stage of 7, 15, 30');
        $told = $this->toldTo($this->userId);
        self::assertCount(1, $told);
        self::assertSame('invoice.reminder_due', $told[0]['type']);
        $said = array_intersect_key($told[0]['payload'], array_flip(['amount_due', 'currency', 'customer', 'days_late', 'scale', 'stage']));
        ksort($said);
        self::assertSame(['amount_due' => '100.000', 'currency' => 'TND', 'customer' => 'Carthage Conseil', 'days_late' => 7, 'scale' => 3, 'stage' => 1], $said);

        $this->runAt('10:00');
        self::assertCount(1, $this->reminders(), 'the same stage is never recorded twice');
        self::assertCount(1, $this->toldTo($this->userId), 'nor told twice');
    }

    /**
     * A shop's computer switched off every evening before the company's hour never runs a pass after it: the stages reached
     * that day are recorded by the first pass of the next.
     */
    public function testAStageReachedOnADayWhoseHourPassedWithTheComputerOffIsRecordedTheNextMorning(): void
    {
        $this->set('reminders.hour', 20, null);
        $yesterday = $this->issue('100');
        $this->dueDaysAgo($yesterday, 8);
        $today = $this->issue('100');
        $this->dueDaysAgo($today, 7);

        $this->runAt('08:30');

        self::assertSame([[$yesterday, 1, 8]], $this->reminders(), 'reached yesterday, it waited for the hour long enough; the one reached today still waits for it');
        self::assertCount(1, $this->toldTo($this->userId));

        $this->runAt('20:05');
        self::assertCount(2, $this->reminders(), 'the hour come, today\'s is recorded, and yesterday\'s not again');
    }

    /** The invoice's page lists its reminders, and hears the worker record one (hunt C4). */
    public function testARecordedStageIsSaidToTheCompanyAsAChangeOfItsInvoice(): void
    {
        $invoice = $this->issue('100');
        $this->dueDaysAgo($invoice, 8);
        // A kernel of its own, whose live changes the recorder hears: the last request's has its publisher already.
        static::ensureKernelShutdown();
        $publisher = new RecordingRealtimePublisher();
        static::getContainer()->set(RealtimePublisher::class, $publisher);

        $this->runAt('09:05');

        $said = array_values(array_filter($publisher->pushed, static fn (array $push): bool => 'invoice.reminded' === ($push['data']['action'] ?? null)));
        self::assertCount(1, $said);
        self::assertSame('company:'.$this->company->getId()->toRfc4122(), $said[0]['channel']);
        self::assertSame(['invoice', $invoice], [$said[0]['data']['kind'] ?? null, $said[0]['data']['id'] ?? null]);
    }

    public function testAnInvoiceAlreadyFarLateRecordsOnlyTheHighestStageReached(): void
    {
        $invoice = $this->issue('100');
        $this->dueDaysAgo($invoice, 40);

        $this->runAt('09:00');

        self::assertSame([[$invoice, 3, 40]], $this->reminders(), 'one reminder, the third, not three at once');
        self::assertCount(1, $this->toldTo($this->userId));
    }

    public function testDueTodayIsNotLateAndAPaidInvoiceIsNotReminded(): void
    {
        $dueToday = $this->issue('100');
        $this->dueDaysAgo($dueToday, 0);
        $paid = $this->issue('50');
        $this->dueDaysAgo($paid, 20);
        $this->pay($paid, '50');

        $this->runAt('12:00');

        self::assertSame([], $this->reminders());
    }

    public function testACustomerLeftOutOfRemindersAndACompanyCalendarAreBothHeard(): void
    {
        $this->set('reminders.stages', '3, 10', null);
        $this->set('reminders.hour', 7, null);
        $first = $this->issue('100');
        $this->dueDaysAgo($first, 4);
        $otherCustomer = $this->customer('CLI-0002', 'Sans relance')->getId()->toRfc4122();
        $this->set('reminders.enabled', false, Uuid::fromString($otherCustomer));
        $second = $this->issue('100', $otherCustomer);
        $this->dueDaysAgo($second, 30);

        $this->runAt('07:10');

        self::assertSame([[$first, 1, 4]], $this->reminders(), 'the company\'s own stages and hour; a customer switched off is left out');
    }

    public function testRemindersSwitchedOffForTheCompanyRecordNothing(): void
    {
        $this->set('reminders.enabled', false, null);
        $invoice = $this->issue('100');
        $this->dueDaysAgo($invoice, 20);

        $this->runAt('18:00');

        self::assertSame([], $this->reminders());
    }

    public function testTheInvoiceSaysWhichStagesItReached(): void
    {
        $invoice = $this->issue('100');
        $this->dueDaysAgo($invoice, 16);
        $this->runAt('09:00');

        $this->getJson($this->companyPath().'/invoices/'.$invoice.'/reminders');

        self::assertResponseIsSuccessful();
        $rows = $this->jsonList();
        self::assertCount(1, $rows);
        self::assertSame([2, 16], [$rows[0]['stage'] ?? null, $rows[0]['daysLate'] ?? null]);
        self::assertIsString($rows[0]['reachedOn'] ?? null);
    }

    public function testLateFeesAreOffUntilTheCompanyTurnsThemOn(): void
    {
        $this->set('late_fees.tiers', '10', null);
        $invoice = $this->issue('100');
        $this->dueDaysAgo($invoice, 8);

        $this->runAt('09:00');

        self::assertSame([[$invoice, 1, 8]], $this->reminders(), 'the reminder is still recorded');
        self::assertSame([], $this->drafts(), 'tiers written but the fee left off: no fee is drafted');
        self::assertSame(['invoice.reminder_due'], array_column($this->toldTo($this->userId), 'type'));
    }

    public function testTheStagesTierDraftsTheFeeForTheCustomerAndNeverIssuesIt(): void
    {
        $this->set('late_fees.enabled', true, null);
        $this->set('late_fees.tiers', '5 ; 10', null);
        $invoice = $this->issue('100');
        $number = $this->stringAt($this->getInvoice($invoice), 'number');
        $this->dueDaysAgo($invoice, 16);

        $this->runAt('09:00');

        $drafts = $this->drafts();
        self::assertCount(1, $drafts, 'one fee, for the stage reached');
        $fee = $this->getInvoice($drafts[0]);
        self::assertSame(['draft', null, $this->customerId], [$fee['status'] ?? '', \array_key_exists('number', $fee) ? $fee['number'] : 'no number field', $fee['customerId'] ?? ''], 'a draft for the late invoice\'s customer, never issued');
        $lines = $fee['lines'] ?? null;
        self::assertIsArray($lines);
        self::assertCount(1, $lines);
        self::assertIsArray($lines[0]);
        self::assertSame(['10.0000', []], [$lines[0]['unitPriceNet'] ?? '', $lines[0]['taxComponentIds'] ?? null], 'the second tier, with no tax on the line until a person adds one');
        $description = $lines[0]['description'] ?? '';
        self::assertIsString($description);
        self::assertStringContainsString($number, $description, 'the line names the late invoice');
        self::assertStringContainsString('relance 2', $description);

        $told = $this->toldTo($this->userId);
        self::assertSame(['invoice.late_fee_drafted'], array_column($told, 'type'), 'one notice, saying the fee is drafted');
        self::assertSame(['10.000', $drafts[0], 2, 3], [$told[0]['payload']['late_fee'] ?? null, $told[0]['payload']['late_fee_invoice_id'] ?? null, $told[0]['payload']['stage'] ?? null, $told[0]['payload']['scale'] ?? null]);

        $this->getJson($this->companyPath().'/invoices/'.$invoice.'/reminders');
        self::assertResponseIsSuccessful();
        self::assertSame($drafts[0], $this->jsonList()[0]['lateFeeInvoiceId'] ?? null, 'the stage names the fee it drafted');

        $this->runAt('11:00');
        self::assertCount(1, $this->drafts(), 'never drafted twice for one stage');
    }

    public function testTheFeesLineTakesTheCompanysOwnWords(): void
    {
        $this->set('late_fees.enabled', true, null);
        $this->set('late_fees.tiers', '5', null);
        $this->em()->persist(new TextOverride($this->company, new TextAddress('fr', 'pdf', 'invoice.late_fee_line'), 'Pénalité %number%, rappel %stage%, %days% jour|Pénalité %number%, rappel %stage%, %days% jours', 'shipped', self::heldNow()));
        $this->em()->flush();
        $invoice = $this->issue('100');
        $number = $this->stringAt($this->getInvoice($invoice), 'number');
        $this->dueDaysAgo($invoice, 8);

        $this->runAt('09:00');

        $drafts = $this->drafts();
        self::assertCount(1, $drafts);
        $lines = $this->getInvoice($drafts[0])['lines'] ?? null;
        self::assertIsArray($lines);
        self::assertIsArray($lines[0]);
        self::assertSame("Pénalité $number, rappel 1, 8 jours", $lines[0]['description'] ?? null);
    }

    /**
     * A business exempts a good customer from fees as it does from reminders: the customer's own « non » keeps it
     * reminded and charged nothing, while the company's other customers are charged as before.
     */
    public function testACustomerExemptFromLateFeesIsRemindedAndChargedNothing(): void
    {
        $this->set('late_fees.enabled', true, null);
        $this->set('late_fees.tiers', '5 ; 10', null);
        $charged = $this->issue('100');
        $this->dueDaysAgo($charged, 16);
        $exempt = $this->customer('CLI-0002', 'Sans frais');
        $this->set('late_fees.enabled', false, $exempt->getId());
        $spared = $this->issue('100', $exempt->getId()->toRfc4122());
        $this->dueDaysAgo($spared, 16);

        $this->runAt('09:00');

        $stages = \array_map(static fn (array $reminder): array => [$reminder[0], $reminder[1]], $this->reminders());
        sort($stages);
        $expected = [[$charged, 2], [$spared, 2]];
        sort($expected);
        self::assertSame($expected, $stages, 'both reminded at the stage reached');
        $drafts = $this->drafts();
        self::assertCount(1, $drafts, 'one fee, for the customer charged');
        self::assertSame($this->customerId, $this->getInvoice($drafts[0])['customerId'] ?? null);
    }

    /** A customer group exempted from fees charges none of its customers, as it reminds none when switched off. */
    public function testAGroupExemptFromLateFeesChargesNoneOfItsCustomers(): void
    {
        $this->set('late_fees.enabled', true, null);
        $this->set('late_fees.tiers', '5 ; 10', null);
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('no company');
        $group = CustomerGroup::create($company, 'Fidèles', null, self::heldNow());
        $this->em()->persist($group);
        $this->em()->flush();
        static::getContainer()->get(ChangeSettings::class)->change(new SettingContext($company, customerGroupId: $group->getId()), 'late_fees.enabled', SettingLevel::CustomerGroup, false, null);
        $member = $this->customer('CLI-0002', 'Fidèle', group: $group);
        $invoice = $this->issue('100', $member->getId()->toRfc4122());
        $this->dueDaysAgo($invoice, 16);

        $this->runAt('09:00');

        self::assertSame([[$invoice, 2, 16]], $this->reminders(), 'reminded at the stage reached');
        self::assertSame([], $this->drafts(), 'and charged nothing, as its group says');
    }

    /**
     * The other way round: a company charging no one may charge one customer, at the company's tiers, as a customer's
     * own « oui » to reminders is heard under a company's « non ».
     */
    public function testACustomerChargedWhereTheCompanyChargesNoOne(): void
    {
        $this->set('late_fees.tiers', '5 ; 10', null);
        $other = $this->issue('100');
        $this->dueDaysAgo($other, 16);
        $charged = $this->customer('CLI-0002', 'Avec frais');
        $this->set('late_fees.enabled', true, $charged->getId());
        $invoice = $this->issue('100', $charged->getId()->toRfc4122());
        $this->dueDaysAgo($invoice, 16);

        $this->runAt('09:00');

        $drafts = $this->drafts();
        self::assertCount(1, $drafts, 'one fee, for the one customer charged');
        $fee = $this->getInvoice($drafts[0]);
        self::assertSame($charged->getId()->toRfc4122(), $fee['customerId'] ?? null);
        $lines = $fee['lines'] ?? null;
        self::assertIsArray($lines);
        self::assertIsArray($lines[0] ?? null);
        self::assertSame('10.0000', $lines[0]['unitPriceNet'] ?? null, 'at the company\'s second tier');
    }

    /**
     * An invoice made out to a customer merged into another stays its own, but the customer it is chased from is the one
     * kept: the merge handed that customer the settings, so its own say whether to remind and in which language the fee is
     * worded, the fee is drafted for it, and the notice names it.
     */
    public function testAnInvoiceOfACustomerMergedAwayIsChasedAsTheCustomerKept(): void
    {
        $this->set('late_fees.enabled', true, null);
        $this->set('late_fees.tiers', '5 ; 10', null);
        $kept = $this->customer('CLI-0002', 'Grossiste Nabeul')->getId();
        $this->set('document.language', 'en', $kept);
        $invoice = $this->issue('100');
        $number = $this->stringAt($this->getInvoice($invoice), 'number');
        $this->dueDaysAgo($invoice, 16);
        $keptOutOfReminders = $this->customer('CLI-0003', 'Sans relance')->getId();
        $this->set('reminders.enabled', false, $keptOutOfReminders);
        $mergedIntoTheOneOut = $this->customer('CLI-0004', 'Ancien compte')->getId()->toRfc4122();
        $notReminded = $this->issue('100', $mergedIntoTheOneOut);
        $this->dueDaysAgo($notReminded, 16);
        $merge = 'UPDATE customer SET merged_into_id = ?, is_active = false WHERE id = ?';
        $this->em()->getConnection()->executeStatement($merge, [$kept->toRfc4122(), $this->customerId]);
        $this->em()->getConnection()->executeStatement($merge, [$keptOutOfReminders->toRfc4122(), $mergedIntoTheOneOut]);

        $this->runAt('09:00');

        self::assertSame([[$invoice, 2, 16]], $this->reminders(), 'the customer kept out of reminders leaves out what was merged into it');
        $told = $this->toldTo($this->userId);
        self::assertSame(
            [['invoice.late_fee_drafted', 'Grossiste Nabeul', $kept->toRfc4122()]],
            \array_map(static fn (array $notice): array => [$notice['type'], $notice['payload']['customer'] ?? null, $notice['payload']['customer_id'] ?? null], $told),
        );
        $fee = $this->getInvoice($this->drafts()[0]);
        self::assertSame($kept->toRfc4122(), $fee['customerId'] ?? null, 'the fee is drafted for the customer kept');
        $lines = $fee['lines'] ?? null;
        self::assertIsArray($lines);
        self::assertIsArray($lines[0] ?? null);
        self::assertSame("Late fee: invoice $number, reminder 2 (16 days late)", $lines[0]['description'] ?? null, 'in the language of the customer kept');
        self::assertSame($this->customerId, $this->getInvoice($invoice)['customerId'] ?? null, 'the late invoice stays with the customer merged away');
    }

    public function testAShareIsOfWhatTheInvoiceStillOwes(): void
    {
        $this->set('late_fees.enabled', true, null);
        $this->set('late_fees.tiers', '2 %', null);
        $invoice = $this->issue('200');
        $this->pay($invoice, '50');
        $this->dueDaysAgo($invoice, 7);

        $this->runAt('09:00');

        $drafts = $this->drafts();
        self::assertCount(1, $drafts);
        self::assertSame('3.000', $this->getInvoice($drafts[0])['totalNet'] ?? null, '2 % of the 150 still owed');
    }

    public function testAFeeIsNeverChargedOnAFeeAndAStageWithNoTierChargesNothing(): void
    {
        $this->set('late_fees.enabled', true, null);
        $this->set('late_fees.tiers', '10 ; ; 30', null);
        $invoice = $this->issue('100');
        $this->dueDaysAgo($invoice, 8);
        $this->runAt('09:00');
        $fee = $this->drafts()[0] ?? self::fail('the first stage drafts its fee');
        $this->postJson($this->companyPath().'/invoices/'.$fee.'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->dueDaysAgo($fee, 40);
        $this->dueDaysAgo($invoice, 16);

        $this->runAt('10:00');

        self::assertSame([], $this->drafts(), 'the fee, late itself, is reminded but draws no fee; the second stage has no tier');
        self::assertContains([$fee, 3, 40], $this->reminders(), 'the fee is still reminded');
    }

    /**
     * A stage reached is recorded, its fee drafted and the notice told together: a pass that breaks in between leaves none
     * of them, so the next one does all three rather than finding the stage done and the fee never charged.
     */
    #[TestWith([true, 'invoice.late_fee_drafted'])]
    #[TestWith([false, 'invoice.reminder_due'])]
    public function testAPassThatBreaksOnAnInvoiceLeavesItToTheNextPassWhole(bool $charged, string $told): void
    {
        $this->set('late_fees.enabled', $charged, null);
        $this->set('late_fees.tiers', '10', null);
        $invoice = $this->issue('100');
        $this->dueDaysAgo($invoice, 8);

        $this->inboxDown();
        $this->runAt('09:00');
        $this->inboxBack();

        self::assertSame([[], [], []], [$this->reminders(), $this->drafts(), $this->toldTo($this->userId)]);

        $this->runAt('10:00');

        self::assertSame([[$invoice, 1, 8]], $this->reminders());
        self::assertCount($charged ? 1 : 0, $this->drafts());
        self::assertSame([$told], array_column($this->toldTo($this->userId), 'type'));
    }

    public function testAFeeThatCannotBeDraftedLeavesTheReminderStanding(): void
    {
        $this->set('late_fees.enabled', true, null);
        $this->set('late_fees.tiers', '10', null);
        $invoice = $this->issue('100');
        $this->dueDaysAgo($invoice, 8);
        $this->em()->getConnection()->executeStatement("UPDATE unit SET code = 'XXX' WHERE company_id = :c AND code = 'C62'", ['c' => $this->company->getId()->toRfc4122()]);

        $this->runAt('09:00');

        self::assertSame([[$invoice, 1, 8]], $this->reminders());
        self::assertSame([], $this->drafts());
        $told = $this->toldTo($this->userId);
        self::assertSame(['invoice.late_fee_not_drafted'], array_column($told, 'type'), 'the fee the company charges is said as not drafted, never as no fee');
        self::assertSame(['unit_missing', 'C62', '10.000'], [$told[0]['payload']['reason'] ?? null, $told[0]['payload']['code'] ?? null, $told[0]['payload']['late_fee'] ?? null]);

        $this->runAt('10:00');

        self::assertCount(1, $this->toldTo($this->userId), 'a stage reminded is said once, its fee missing or not, however often the run passes');
    }

    /**
     * The fee's line carries the taxes the company named for it (docs/SPEC.md § 7, 2026-11-18 11:25, A60), each by its
     * code, which a tax never changes; none named keeps today's untaxed line, which the first fee test holds.
     */
    public function testTheFeeLineCarriesTheTaxesTheCompanyNamedForIt(): void
    {
        $this->set('late_fees.enabled', true, null);
        $this->set('late_fees.tiers', '10', null);
        $this->set('late_fees.line_taxes', ['TVA19', 'FODEC'], null);
        $invoice = $this->issue('100');
        $this->dueDaysAgo($invoice, 8);

        $this->runAt('09:00');

        self::assertSame($this->taxIds(['TVA19', 'FODEC']), $this->feeLineTaxIds(), 'the line carries the taxes named');
        self::assertSame(['invoice.late_fee_drafted'], array_column($this->toldTo($this->userId), 'type'));
    }

    /** The customer's regime still decides what it is charged: an exempt customer's fee carries no VAT, the levy stays. */
    public function testATaxTheCustomersRegimeDoesNotChargeIsLeftOffItsFee(): void
    {
        $this->set('late_fees.enabled', true, null);
        $this->set('late_fees.tiers', '10', null);
        $this->set('late_fees.line_taxes', ['TVA19', 'FODEC'], null);
        $exempt = $this->customer('CLI-0009', 'Exportateur', 'exempt')->getId()->toRfc4122();
        $invoice = $this->issue('100', $exempt);
        $this->dueDaysAgo($invoice, 8);

        $this->runAt('09:00');

        self::assertSame($this->taxIds(['FODEC']), $this->feeLineTaxIds(), 'the regime leaves out the VAT, as it does on any line');
    }

    /**
     * A tax named for the fee and retired since is never dropped from it unsaid, nor charged: the fee is not drafted and
     * whoever issues invoices is told which tax stopped it, so the fee is drafted by hand or the setting put right.
     */
    public function testATaxRetiredSinceItWasNamedStopsTheFeeAndSaysWhich(): void
    {
        $this->set('late_fees.enabled', true, null);
        $this->set('late_fees.tiers', '10', null);
        $this->set('late_fees.line_taxes', ['TVA19'], null);
        $invoice = $this->issue('100');
        $this->dueDaysAgo($invoice, 8);
        $this->em()->getConnection()->executeStatement("UPDATE tax_component SET is_active = false WHERE company_id = :c AND code = 'TVA19'", ['c' => $this->company->getId()->toRfc4122()]);

        $this->runAt('09:00');

        self::assertSame([[$invoice, 1, 8]], $this->reminders(), 'the reminder stands');
        self::assertSame([], $this->drafts(), 'no fee drafted under-taxed');
        $told = $this->toldTo($this->userId);
        self::assertSame(['invoice.late_fee_not_drafted'], array_column($told, 'type'));
        self::assertSame(['tax_retired', 'TVA19'], [$told[0]['payload']['reason'] ?? null, $told[0]['payload']['code'] ?? null]);
    }

    /**
     * @param list<string> $codes
     *
     * @return list<string> the company's taxes of these codes, by id, in that order
     */
    private function taxIds(array $codes): array
    {
        return \array_map(function (string $code): string {
            $id = $this->em()->getConnection()->fetchOne('SELECT id FROM tax_component WHERE company_id = :c AND code = :code', ['c' => $this->company->getId()->toRfc4122(), 'code' => $code]);
            self::assertIsString($id, $code);

            return $id;
        }, $codes);
    }

    /** @return list<mixed> the taxes of the one fee drafted, by id */
    private function feeLineTaxIds(): array
    {
        $drafts = $this->drafts();
        self::assertCount(1, $drafts, 'one fee drafted');
        $lines = $this->getInvoice($drafts[0])['lines'] ?? null;
        self::assertIsArray($lines);
        self::assertIsArray($lines[0] ?? null);
        $ids = $lines[0]['taxComponentIds'] ?? null;
        self::assertIsArray($ids);

        return array_values($ids);
    }

    /** @return list<string> the company's drafts, oldest first */
    private function drafts(): array
    {
        $ids = $this->em()->getConnection()->fetchFirstColumn("SELECT id FROM invoice WHERE company_id = :c AND status = 'draft' ORDER BY created_at, id", ['c' => $this->company->getId()->toRfc4122()]);

        return \array_map(static fn (mixed $id): string => \is_string($id) ? $id : throw new \UnexpectedValueException('an invoice id'), $ids);
    }

    /** @return array<string, mixed> */
    private function getInvoice(string $id): array
    {
        $this->getJson($this->companyPath().'/invoices/'.$id);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /** Runs the reminders as the hourly task would, at a time of the company's own day, today. */
    private function runAt(string $time): void
    {
        $zone = new \DateTimeZone($this->company->getTimezone());
        Clock::set(new MockClock(new \DateTimeImmutable(self::dayOf($this->company).' '.$time, $zone)));
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('no company');
        static::getContainer()->get(RemindLateInvoices::class)->handle($company);
    }

    /** @return list<array{0: string, 1: int, 2: int}> invoice, stage and days late, by invoice then stage */
    private function reminders(): array
    {
        $rows = $this->em()->getConnection()->fetchAllAssociative('SELECT invoice_id, stage, days_late FROM invoice_reminder WHERE company_id = :c ORDER BY invoice_id, stage', ['c' => $this->company->getId()->toRfc4122()]);
        $out = [];
        foreach ($rows as $row) {
            self::assertIsString($row['invoice_id']);
            self::assertIsInt($row['stage']);
            self::assertIsInt($row['days_late']);
            $out[] = [$row['invoice_id'], $row['stage'], $row['days_late']];
        }

        return $out;
    }

    /** @return list<array{type: string, payload: array<mixed>}> */
    private function toldTo(string $userId): array
    {
        $rows = $this->em()->getConnection()->fetchAllAssociative("SELECT type, payload FROM inbox_item WHERE recipient_id = :u AND type IN ('invoice.reminder_due', 'invoice.late_fee_drafted', 'invoice.late_fee_not_drafted') ORDER BY created_at, id", ['u' => $userId]);
        $out = [];
        foreach ($rows as $row) {
            self::assertIsString($row['type']);
            self::assertIsString($row['payload']);
            $payload = json_decode($row['payload'], true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $out[] = ['type' => $row['type'], 'payload' => $payload];
        }

        return $out;
    }

    private function dueDaysAgo(string $invoiceId, int $days): void
    {
        $day = self::dayAsDate($this->company)->modify(\sprintf('-%d days', $days));
        $this->pastFiscalGuard('places an issued invoice\'s due day in the past, where the reminders read it', 'UPDATE invoice SET due_date = :day WHERE id = :id', ['day' => $day->format('Y-m-d'), 'id' => $invoiceId]);
    }

    private function set(string $key, mixed $value, ?Uuid $customerId): void
    {
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('no company');
        static::getContainer()->get(ChangeSettings::class)->change(
            new SettingContext($company, customerId: $customerId),
            $key,
            null === $customerId ? SettingLevel::Company : SettingLevel::Customer,
            $value,
            null,
        );
    }

    private function issue(string $net, ?string $customerId = null): string
    {
        $this->postJson($this->companyPath().'/invoices', [
            'customerId' => $customerId ?? $this->customerId,
            'establishmentId' => null,
            'supplyDate' => null,
            'paymentTermsDays' => null,
            'customerReference' => null,
            'notesPrinted' => null,
            'notesInternal' => null,
            'discountAmount' => null,
            'documentTaxComponentIds' => [],
            'lines' => [['description' => 'Prestation', 'quantity' => '1', 'unitId' => $this->unitId(), 'unitPriceNet' => $net, 'taxComponentIds' => []]],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = $this->stringAt($this->json(), 'id');
        $this->postJson($this->companyPath().'/invoices/'.$id.'/issue', null);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        return $id;
    }

    private function pay(string $invoiceId, string $amount): void
    {
        $this->postJson($this->companyPath().'/invoices/'.$invoiceId.'/payments', ['date' => self::dayOf($this->company), 'amount' => $amount, 'method' => 'transfer']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    private function unitId(): string
    {
        $unit = static::getContainer()->get(UnitRepository::class)->ofCodeInCompany('C62', $this->company->getId());
        self::assertNotNull($unit);

        return $unit->getId()->toRfc4122();
    }

    private function customer(string $number, string $name, string $regime = 'standard', ?CustomerGroup $group = null): Customer
    {
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', $regime);
        self::assertNotNull($regime);
        $company = $this->em()->find(Company::class, $this->company->getId()) ?? throw new \LogicException('no company');
        $customer = Customer::create($company, $number, self::aTunisianBusiness($name), $group, $regime, [], self::heldNow());
        $this->em()->persist($customer);
        $this->em()->flush();

        return $customer;
    }

    private function companyPath(): string
    {
        return '/api/companies/'.$this->company->getId()->toRfc4122();
    }
}
