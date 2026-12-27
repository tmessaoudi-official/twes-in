<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Closing;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Files\Application\DeleteLeftBytes;
use App\Files\Application\Files;
use App\Shared\Application\LiveChange;
use App\Shared\Application\LiveChanges;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\Transactions;
use App\Tenancy\Application\Company\CompanyChanges;
use App\Tenancy\Application\Company\CreateCompany;
use App\Tenancy\Domain\Repository\CompanyRepository;
use Psr\Clock\ClockInterface;

/**
 * Removes every company closed down whose last day kept has passed and whose owners were told so in time
 * (TellClosedCompaniesNearRemoval), each in a transaction of its own: every row that is its own goes with it, then the
 * bytes of its files once that is committed, for bytes without a record are only unused.
 * One that fails keeps none of the others waiting.
 * The journal keeps its entries, which name the company by its id only, and the removal itself.
 */
final readonly class RemoveClosedCompanies implements DeclaresAuditActions
{
    public const string REMOVED = 'company.removed';

    public function __construct(
        private CompanyRepository $companies,
        private Files $files,
        private DeleteLeftBytes $bytes,
        private PassFailures $failures,
        private AuditTrail $audit,
        private LiveChanges $changes,
        private Transactions $transactions,
        private ClockInterface $clock,
        private CompanyChanges $companyChanges,
    ) {
    }

    /** @return int how many companies were removed */
    public function handle(): int
    {
        $today = new \DateTimeImmutable($this->clock->now()->format('Y-m-d'));
        $removed = 0;
        foreach ($this->companies->closedDownKeptUntilBefore($today) as $company) {
            $companyId = $company->getId();
            try {
                $keys = $this->transactions->run(function () use ($company, $companyId, $today): array {
                    $keys = $this->files->storageKeysOf($companyId);
                    // Said while its members are still known: their memberships go with it.
                    $this->companyChanges->said($company, self::REMOVED);
                    $this->companies->removeWhole($company, $today);
                    $this->audit->record(new AuditEntry(CreateCompany::ENTITY_TYPE, $companyId, self::REMOVED, null));
                    // The journal names no company any more, so it says this to nobody: the platform's list is told here.
                    $this->changes->stage(new LiveChange(CreateCompany::ENTITY_TYPE, $companyId, self::REMOVED, null, $companyId));

                    return $keys;
                });
            } catch (\Throwable $failure) {
                $this->failures->letGo($failure, 'The closed company {company} could not be removed: {reason}', ['company' => $companyId->toRfc4122()]);

                continue;
            }
            $this->bytes->under($keys);
            ++$removed;
        }

        return $removed;
    }

    public function auditActions(): array
    {
        return [
            self::REMOVED => new Recorded(CreateCompany::ENTITY_TYPE, AuditScope::Outside),
        ];
    }
}
