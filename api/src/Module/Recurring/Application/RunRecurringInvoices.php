<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Recurring\Application;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Module\Recurring\Domain\Repository\RecurringInvoiceRepository;
use App\Module\Recurring\Domain\ValueObject\StopCause;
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
 * The worker's pass over a company's recurring invoices: each occurrence due by the company's day becomes a draft
 * copied from its model, and whoever writes invoices is told it waits for them; nothing is issued. Drafting an
 * occurrence and moving to the next happen in one transaction, on the schedule locked and read again, so a pass run
 * twice, or two at once, drafts each occurrence once. A schedule whose model can no longer be copied is paused and
 * said so, with why; one that fails is said and left to the next pass, and the others still run. Occurrences missed while the worker was down are drafted on the next pass, a bounded number at a time.
 * Drafts are free of a closed period: issuing one dated in it is what `AllocateNumber` refuses.
 */
final readonly class RunRecurringInvoices implements DeclaresAuditActions
{
    public const string DRAFTED = 'invoice.recurring_drafted';
    public const string STOPPED = 'invoice.recurring_stopped';
    /** What a notice says its model is when it has no number to name it by. */
    public const string MODEL_DRAFT = 'draft';
    /** Who is told: whoever writes invoices. */
    public const string PERMISSION = 'invoice.write';
    private const string AUDIT_DRAFTED = 'recurring_invoice.drafted';
    private const string AUDIT_PAUSED = 'recurring_invoice.paused';

    public function __construct(
        private ManageRecurringInvoices $manage,
        private RecurringInvoiceRepository $recurring,
        private RecurringDrafts $drafts,
        private RecurringModels $models,
        private MembershipRepository $memberships,
        private Notifications $notifications,
        private AuditTrail $audit,
        private Transactions $transactions,
        private CompanyRepository $companies,
        private PassFailures $failures,
        private ClockInterface $clock,
        /** What one pass drafts for one schedule at most, the operator's: the rest waits for the next pass. */
        private int $mostPerPass,
    ) {
    }

    /** @return int how many drafts were made */
    public function handle(Company $company): int
    {
        $today = $this->manage->today($company);
        $made = 0;
        $companyId = $company->getId();
        foreach ($this->recurring->dueOn($companyId, $today) as $id) {
            try {
                // Read again on each schedule's turn: what a failing one lets go takes every record read before with it.
                $company = $this->companies->ofId($companyId);
                for ($pass = 0; null !== $company && $pass < $this->mostPerPass; ++$pass) {
                    // Told in the draft's own unit: an occurrence drafted and told to nobody is never told again.
                    $outcome = $this->transactions->run(function () use ($company, $id, $today): ?string {
                        $outcome = $this->draftNext($company, $id, $today);
                        if (null !== $outcome) {
                            $this->tell($company, $outcome['type'], $outcome['payload']);
                        }

                        return $outcome['type'] ?? null;
                    });
                    if (null === $outcome || self::STOPPED === $outcome) {
                        break;
                    }
                    ++$made;
                }
            } catch (\Throwable $failure) {
                $this->failures->letGo($failure, 'The recurring invoice {schedule} of {company} did not run; the next pass tries again: {reason}', ['schedule' => $id->toRfc4122(), 'company' => $companyId->toRfc4122()]);
            }
        }

        return $made;
    }

    /**
     * The next due occurrence of one schedule, drafted; null when nothing is due any more.
     *
     * @return array{type: string, payload: array<string, string>}|null
     */
    private function draftNext(Company $company, Uuid $id, \DateTimeImmutable $today): ?array
    {
        $recurring = $this->recurring->lockedOfIdInCompany($id, $company->getId());
        if (null === $recurring || !$recurring->isDueOn($today)) {
            return null;
        }
        $dueOn = $recurring->getRecurrence()->nextOn?->format('Y-m-d') ?? $today->format('Y-m-d');
        $model = $this->models->describe($company, $recurring->getModelInvoiceId());
        $draft = null === $model ? StopCause::Gone : $this->drafts->draftFrom($company, $recurring->getModelInvoiceId(), $recurring->getId(), $dueOn);
        $payload = ['recurringInvoiceId' => $id->toRfc4122(), 'customer' => $model->customerName ?? '', 'number' => $model->number ?? ''];
        if ($draft instanceof StopCause) {
            $recurring->stop($draft, $this->clock->now());
            $this->recurring->save($recurring);
            $this->audit->record(new AuditEntry(ManageRecurringInvoices::ENTITY_TYPE, $id, self::AUDIT_PAUSED, null, ['fields' => ['paused', 'stoppedBy']], $company->getId()));

            return ['type' => self::STOPPED, 'payload' => [...$payload, 'cause' => $draft->value]];
        }
        $recurring->drafted($draft, $this->clock->now());
        $this->recurring->save($recurring);
        $this->audit->record(new AuditEntry(ManageRecurringInvoices::ENTITY_TYPE, $id, self::AUDIT_DRAFTED, null, ['fields' => ['drafted', 'nextOn', 'lastInvoiceId']], $company->getId()));

        return ['type' => self::DRAFTED, 'payload' => [...$payload, 'model' => '' === $payload['number'] ? self::MODEL_DRAFT : 'numbered', 'invoiceId' => $draft->toRfc4122(), 'dueOn' => $dueOn]];
    }

    /** @param array<string, string> $payload */
    private function tell(Company $company, string $type, array $payload): void
    {
        foreach ($this->memberships->ofCompany($company->getId()) as $membership) {
            if ($membership->getRole()->grants(self::PERMISSION)) {
                $this->notifications->publish(new Notification('user:'.$membership->getUser()->getId()->toRfc4122(), $type, $payload, $company->getId()->toRfc4122()));
            }
        }
    }

    public function auditActions(): array
    {
        return [
            self::AUDIT_DRAFTED => new Recorded(ManageRecurringInvoices::ENTITY_TYPE, AuditScope::Company),
            self::AUDIT_PAUSED => new Recorded(ManageRecurringInvoices::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
