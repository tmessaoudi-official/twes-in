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
use App\Module\Recurring\Domain\Exception\InvalidRecurringInvoice;
use App\Module\Recurring\Domain\Model\RecurringInvoice;
use App\Module\Recurring\Domain\Repository\RecurringInvoiceRepository;
use App\Shared\Application\RecordChanged;
use App\Shared\Application\RecordVersions;
use App\Shared\Application\Transactions;
use App\Shared\Domain\Exception\InvalidSchedule;
use App\Shared\Domain\Model\Schedule;
use App\Tenancy\Domain\Model\Company;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A company's recurring invoices: made from one of its invoices, which each occurrence copies, and revised (how often,
 * the last day, paused or not). Audited with the names of the fields a revision changed. One is deleted as every record
 * is, through the records' own removal, which leaves the drafts already made as they are. A day is the company's own.
 */
final readonly class ManageRecurringInvoices implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'recurring_invoice';
    public const string CREATED = 'recurring_invoice.created';
    public const string REVISED = 'recurring_invoice.revised';

    public function __construct(
        private RecurringInvoiceRepository $recurring,
        private RecurringModels $models,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private Transactions $transactions,
        private RecordVersions $versions,
    ) {
    }

    /** @return list<RecurringInvoice> */
    public function list(Company $company): array
    {
        return $this->recurring->ofCompany($company->getId());
    }

    /** @throws RecurringInvoiceNotFound */
    public function get(Company $company, Uuid $id): RecurringInvoice
    {
        return $this->recurring->ofIdInCompany($id, $company->getId()) ?? throw new RecurringInvoiceNotFound();
    }

    /**
     * What the list and a page show of each model and of the last draft made, keyed by its id; one that is not there
     * any more is left out.
     *
     * @param list<RecurringInvoice> $recurring
     *
     * @return array<string, RecurringModel>
     */
    public function models(Company $company, array $recurring): array
    {
        $ids = [];
        foreach ($recurring as $one) {
            $ids[$one->getModelInvoiceId()->toRfc4122()] = $one->getModelInvoiceId();
            if (null !== $last = $one->getLastInvoiceId()) {
                $ids[$last->toRfc4122()] = $last;
            }
        }

        return $this->models->describeAll($company, array_values($ids));
    }

    /**
     * @throws InvalidRecurringInvoice
     * @throws InvalidSchedule
     */
    public function create(Company $company, Uuid $modelInvoiceId, Schedule $schedule, \DateTimeImmutable $startsOn, ?\DateTimeImmutable $endsOn, ?Uuid $actorUserId): RecurringInvoice
    {
        return $this->transactions->run(function () use ($company, $modelInvoiceId, $schedule, $startsOn, $endsOn, $actorUserId): RecurringInvoice {
            $model = $this->models->describe($company, $modelInvoiceId)
                ?? throw new InvalidRecurringInvoice('modelInvoiceId', 'No invoice of this company has this id.', 'unknown_choice');
            if (!$model->copiable) {
                throw new InvalidRecurringInvoice('modelInvoiceId', 'A credit note, a deposit invoice or a cancelled invoice is not made recurring.', 'not_copiable');
            }
            $recurring = new RecurringInvoice($company, $modelInvoiceId, $schedule, $startsOn, $endsOn, $this->today($company), $this->clock->now());
            $this->recurring->save($recurring);
            $this->record($company, $recurring->getId(), self::CREATED, ['modelInvoiceId' => $modelInvoiceId->toRfc4122()], $actorUserId);

            return $recurring;
        });
    }

    /**
     * @throws RecurringInvoiceNotFound
     * @throws InvalidSchedule
     * @throws RecordChanged
     */
    public function revise(Company $company, Uuid $id, Schedule $schedule, ?\DateTimeImmutable $endsOn, bool $paused, ?Uuid $actorUserId, ?int $version = null): RecurringInvoice
    {
        return $this->transactions->run(function () use ($company, $id, $schedule, $endsOn, $paused, $actorUserId, $version): RecurringInvoice {
            $recurring = $this->recurring->lockedOfIdInCompany($id, $company->getId()) ?? throw new RecurringInvoiceNotFound();
            if (null !== $version) {
                $this->versions->expect($recurring, $version);
            }
            $changed = $recurring->revise($schedule, $endsOn, $paused, $this->today($company), $this->clock->now());
            if ([] !== $changed) {
                $this->recurring->save($recurring);
                $this->record($company, $recurring->getId(), self::REVISED, ['fields' => $changed], $actorUserId);
            }

            return $recurring;
        });
    }

    /** The company's calendar day now, as a date. */
    public function today(Company $company): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone($company->getTimezone()))->format('Y-m-d'), new \DateTimeZone('UTC'));
    }

    /** @param array<string, mixed> $changes */
    private function record(Company $company, Uuid $id, string $action, array $changes, ?Uuid $actorUserId): void
    {
        $this->audit->record(new AuditEntry(self::ENTITY_TYPE, $id, $action, $actorUserId, $changes, $company->getId()));
    }

    public function auditActions(): array
    {
        return [
            self::CREATED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::REVISED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
