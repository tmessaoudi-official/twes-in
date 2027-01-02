<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Scheduler;

use App\Module\Invoices\Application\Reminder\RemindLateInvoices;
use App\Module\Invoices\Infrastructure\Module\InvoicesModule;
use App\ModuleRegistry\Application\ModuleStates;
use App\Shared\Application\Pass\PassFailures;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\CompanyRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;
use Symfony\Component\Uid\Uuid;

/**
 * The reminder run, every hour on the worker's schedule: each company decides from its own hour and day, so an hourly
 * pass reaches every timezone, and a pass the worker missed is made up by the next, the next day's included. One company failing is logged and
 * the others still run.
 */
#[AsPeriodicTask(frequency: '1 hour')]
final readonly class RemindLateInvoicesEveryHour
{
    public function __construct(private CompanyRepository $companies, private ModuleStates $modules, private RemindLateInvoices $remind, private PassFailures $failures, private LoggerInterface $logger)
    {
    }

    public function __invoke(): void
    {
        // Their ids, each read again on its turn: what one company's failure lets go takes the others' records with it.
        foreach (\array_map(static fn (Company $company): Uuid => $company->getId(), $this->companies->all()) as $companyId) {
            try {
                $company = $this->companies->ofId($companyId);
                if (null === $company || !$company->isActive() || !$this->modules->isEnabled($companyId, InvoicesModule::KEY)) {
                    continue;
                }
                $recorded = $this->remind->handle($company);
                if ($recorded > 0) {
                    $this->logger->info('{count} reminder stages reached at {company}', ['count' => $recorded, 'company' => $companyId->toRfc4122()]);
                }
            } catch (\Throwable $failure) {
                $this->failures->letGo($failure, 'The reminders of {company} did not run: {reason}', ['company' => $companyId->toRfc4122()]);
            }
        }
    }
}
