<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\RecurringExpenses\Infrastructure\Scheduler;

use App\Module\RecurringExpenses\Application\RunRecurringExpenses;
use App\Module\RecurringExpenses\Infrastructure\Module\RecurringExpensesModule;
use App\ModuleRegistry\Application\ModuleStates;
use App\Shared\Application\Pass\PassFailures;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\CompanyRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;
use Symfony\Component\Uid\Uuid;

/**
 * The recurring expenses' pass, every hour on the worker's schedule: each company's day turns at its own midnight, so
 * an hourly pass drafts an occurrence early on its day wherever the company is, and a pass the worker missed is made
 * up by the next. One company failing is logged and the others still run.
 */
#[AsPeriodicTask(frequency: '1 hour')]
final readonly class RunRecurringExpensesEveryHour
{
    public function __construct(private CompanyRepository $companies, private ModuleStates $modules, private RunRecurringExpenses $run, private PassFailures $failures, private LoggerInterface $logger)
    {
    }

    public function __invoke(): void
    {
        // Their ids, each read again on its turn: what one company's failure lets go takes the others' records with it.
        foreach (\array_map(static fn (Company $company): Uuid => $company->getId(), $this->companies->all()) as $companyId) {
            try {
                $company = $this->companies->ofId($companyId);
                if (null === $company || !$company->isActive() || !$this->modules->isEnabled($companyId, RecurringExpensesModule::KEY)) {
                    continue;
                }
                $made = $this->run->handle($company);
                if ($made > 0) {
                    $this->logger->info('{count} recurring expenses drafted at {company}', ['count' => $made, 'company' => $companyId->toRfc4122()]);
                }
            } catch (\Throwable $failure) {
                $this->failures->letGo($failure, 'The recurring expenses of {company} did not run: {reason}', ['company' => $companyId->toRfc4122()]);
            }
        }
    }
}
