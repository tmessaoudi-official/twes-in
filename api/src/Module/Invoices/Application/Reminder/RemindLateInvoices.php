<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application\Reminder;

use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Module\Customers\Domain\Repository\CustomerRepository;
use App\Module\Invoices\Application\ManageInvoices;
use App\Module\Invoices\Domain\Model\InvoiceReminder;
use App\Module\Invoices\Domain\Repository\InvoiceReminderRepository;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\CompanyRepository;
use App\Tenancy\Domain\Repository\MembershipRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Staged reminders (DOC-20, MON-16). From the company's hour on its own day, every overdue invoice — by the overdue
 * chip's rule — that reached a stage of the calendar it had not reached yet records that stage and tells the people who
 * issue invoices it is time to remind the customer. An invoice already past several stages records only the highest,
 * so switching reminders on never floods anyone. A stage reached on a day no pass ran after the hour, the computer being
 * off, is recorded by the next day's first pass. Where the company charges a late fee at the stage, its draft is
 * written with the stage and the notice says so, or what stopped it; a late fee's own lateness is reminded, never
 * charged. The stage, the fee and the notice are one unit for each invoice: the stage is what stops the next pass, so
 * recorded alone it would lose the fee and the notice for good. One that fails is said and left to the next pass, and
 * the others still have theirs.
 * Nothing reaches the customer here: sending comes with the channels that will read these same stages.
 */
final readonly class RemindLateInvoices
{
    public const string PERMISSION = 'invoice.issue';
    public const string REMINDER_DUE = 'invoice.reminder_due';
    public const string REMINDED = 'invoice.reminded';
    public const string LATE_FEE_DRAFTED = 'invoice.late_fee_drafted';
    /** A fee the company charges at the stage that could not be drafted, told with what stopped it. */
    public const string LATE_FEE_NOT_DRAFTED = 'invoice.late_fee_not_drafted';

    public function __construct(
        private InvoiceRepository $invoices,
        private InvoiceReminderRepository $reminders,
        private CustomerRepository $customers,
        private ReadSetting $settings,
        private MembershipRepository $memberships,
        private Notifications $notifications,
        private CurrencyScales $scales,
        private ClockInterface $clock,
        private DraftLateFee $lateFees,
        private Transactions $transactions,
        private CompanyRepository $companies,
        private PassFailures $failures,
        private LiveChanges $liveChanges,
    ) {
    }

    /** @return int how many stages were recorded */
    public function handle(Company $company): int
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone($company->getTimezone()));
        $context = new SettingContext($company);
        $hour = $this->settings->value($context, ReminderSettings::HOUR);
        if (!\is_int($hour)) {
            return 0;
        }
        // Before the hour, only the stages reached by yesterday count: a computer off from the hour to the next morning
        // would otherwise never record one.
        $daysBack = (int) $now->format('G') < $hour ? 1 : 0;
        $stagesWritten = $this->settings->value($context, ReminderSettings::STAGES);
        $stages = ReminderSettings::stages(\is_string($stagesWritten) ? $stagesWritten : '');
        if ([] === $stages) {
            return 0;
        }

        $today = new \DateTimeImmutable($now->format('Y-m-d'));
        $late = $this->invoices->overdueRows($company->getId(), $today);
        if ([] === $late) {
            return 0;
        }
        $ids = \array_map(static fn (array $row): Uuid => $row['invoiceId'], $late);
        $reached = $this->reminders->highestStages($company->getId(), $ids);
        $fees = array_flip($this->reminders->lateFeesAmong($company->getId(), $ids));
        $scale = $this->scales->of($company->getCurrency());
        $companyId = $company->getId();
        $reminded = [];
        $recorded = 0;
        foreach ($late as $row) {
            $daysLate = (int) $row['dueDate']->diff($today)->days;
            $stage = self::stageFor($stages, $daysLate - $daysBack);
            if (0 === $stage || $stage <= ($reached[$row['invoiceId']->toRfc4122()] ?? 0)) {
                continue;
            }
            // Read again on each invoice's turn: what a failing one lets go takes every record read before with it.
            $company = $this->companies->ofId($companyId);
            if (null === $company) {
                break;
            }
            $customer = $row['customerId']->toRfc4122();
            $reminded[$customer] ??= $this->remindsCustomer($company, $row['customerId']);
            if (!$reminded[$customer]) {
                continue;
            }
            $reminder = new InvoiceReminder($company, $row['invoiceId'], $stage, $daysLate, $today, $this->clock->now());
            $payload = [
                'invoice_id' => $row['invoiceId']->toRfc4122(),
                'number' => $row['number'],
                'customer_id' => $customer,
                'customer' => $row['customerName'],
                'stage' => $stage,
                'days_late' => $daysLate,
                'currency' => $company->getCurrency(),
                'scale' => $scale,
                'company' => $company->getName(),
            ];
            $charged = !isset($fees[$row['invoiceId']->toRfc4122()]);
            try {
                if ($this->transactions->run(fn (): bool => $this->remind($company, $reminder, $charged, $scale, $payload))) {
                    ++$recorded;
                }
            } catch (\Throwable $failure) {
                $this->failures->letGo($failure, 'The reminder of invoice {invoice} at {company} did not run; the next pass tries again: {reason}', ['invoice' => $row['invoiceId']->toRfc4122(), 'company' => $companyId->toRfc4122()]);
            }
        }

        return $recorded;
    }

    /**
     * Records the stage, drafts the fee it charges and tells whoever issues invoices; false where another run already did,
     * or where nothing is due any more: the list was read once for the whole pass, and the fees drafted before this one
     * leave the time for a payment or a credit note. The invoice is held, so its amount is the one the fee is taken on.
     *
     * @param bool                      $charged whether a fee may be drafted on it: never on a fee
     * @param array<string, string|int> $payload
     */
    private function remind(Company $company, InvoiceReminder $reminder, bool $charged, int $scale, array $payload): bool
    {
        $amountDue = $this->invoices->lockedOfIdInCompany($reminder->getInvoiceId(), $company->getId())?->getIssuedFigures()?->amountDue;
        if (null === $amountDue || Decimal::of($amountDue)->compare(0) <= 0) {
            return false;
        }
        $payload['amount_due'] = Decimal::format(Decimal::of($amountDue), $scale);
        if (!$this->reminders->recordOnce($reminder)) {
            return false;
        }
        // Said as a change of its invoice, whose page lists the stages reached: nothing else records it.
        $this->liveChanges->stage(new LiveChange(ManageInvoices::ENTITY_TYPE, $reminder->getInvoiceId(), self::REMINDED, null, $company->getId()));
        try {
            $fee = $charged ? $this->lateFees->handle($company, $reminder->getInvoiceId(), $reminder->getStage(), $reminder->getDaysLate(), $amountDue) : null;
        } catch (LateFeeNotDrafted $missing) {
            // Refused before anything of the fee is kept: the stage stands, and what stopped the fee is told.
            $this->tell($company, self::LATE_FEE_NOT_DRAFTED, [...$payload, 'late_fee' => $missing->fee, 'reason' => $missing->reason, 'code' => $missing->named]);

            return true;
        }
        if (null === $fee) {
            $this->tell($company, self::REMINDER_DUE, $payload);

            return true;
        }
        $this->reminders->recordLateFee($company->getId(), $reminder->getInvoiceId(), $reminder->getStage(), $fee['invoiceId']);
        $this->tell($company, self::LATE_FEE_DRAFTED, [...$payload, 'late_fee' => $fee['fee'], 'late_fee_invoice_id' => $fee['invoiceId']->toRfc4122()]);

        return true;
    }

    /**
     * The highest stage these days late reached, counting from one; zero before the first.
     *
     * @param list<int> $stages smallest first
     */
    public static function stageFor(array $stages, int $daysLate): int
    {
        $reached = 0;
        foreach ($stages as $index => $days) {
            if ($daysLate >= $days) {
                $reached = $index + 1;
            }
        }

        return $reached;
    }

    private function remindsCustomer(Company $company, Uuid $customerId): bool
    {
        $customer = $this->customers->ofIdInCompany($customerId, $company->getId());
        if (null === $customer) {
            return false;
        }

        return true === $this->settings->value(new SettingContext($company, customerGroupId: $customer->standingFor()->getGroup()?->getId(), customerId: $customer->standingFor()->getId()), ReminderSettings::ENABLED);
    }

    /** @param array<string, string|int> $payload */
    private function tell(Company $company, string $type, array $payload): void
    {
        foreach ($this->memberships->ofCompany($company->getId()) as $membership) {
            if ($membership->getRole()->grants(self::PERMISSION)) {
                $this->notifications->publish(new Notification('user:'.$membership->getUser()->getId()->toRfc4122(), $type, $payload, $company->getId()->toRfc4122()));
            }
        }
    }
}
