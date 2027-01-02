<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ModuleRegistry\Application;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\ModuleRegistry\Domain\Model\ModuleInterest;
use App\ModuleRegistry\Domain\Repository\ModuleInterestRepository;
use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Repository\MembershipRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * « Me prévenir » (docs/SPEC.md § 7, 2026-09-26 10:08, row 150). A company asks to be told when a planned module
 * arrives, or stops asking; the operator reads how many companies wait for each; the day a module ships (its key
 * leaves PlannedModules for its own declaration), the members who may switch it on are told, once. Asking and
 * withdrawing are audited as the module's, so the modules page of every other tab reloads.
 */
final readonly class ModuleInterests implements DeclaresAuditActions
{
    public const string RECORDED = 'module.interest_recorded';
    public const string WITHDRAWN = 'module.interest_withdrawn';
    /** The notification: a module the company asked for is here. */
    public const string ARRIVED = 'module.arrived';
    /** Who is told: those who may switch the module on. */
    public const string PERMISSION = 'company.settings';

    public function __construct(
        private ModuleCatalog $catalog,
        private ModuleInterestRepository $rows,
        private MembershipRepository $memberships,
        private Notifications $notifications,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private Transactions $transactions,
        private PassFailures $failures,
    ) {
    }

    /** @return list<string> the planned modules the company waits for, in key order */
    public function keysOf(Uuid $companyId): array
    {
        $keys = \array_map(static fn (ModuleInterest $row) => $row->getKey(), $this->rows->waitingOfCompany($companyId));
        sort($keys);

        return $keys;
    }

    /**
     * @return bool whether the company now waits for the module; asking twice, or withdrawing what was never asked,
     *              records nothing
     *
     * @throws UnknownModule
     * @throws ModuleAlreadyAvailable
     */
    public function set(Company $company, string $key, bool $interested, ?Uuid $actorUserId): bool
    {
        return $this->transactions->run(function () use ($company, $key, $interested, $actorUserId): bool {
            $manifest = $this->catalog->get($key) ?? throw new UnknownModule($key);
            if (null === $manifest->planned) {
                throw new ModuleAlreadyAvailable($key);
            }
            $companyId = $company->getId();
            $row = $this->rows->ofKeyInCompany($key, $companyId);
            if ((null !== $row) === $interested) {
                return $interested;
            }

            if ($interested) {
                $row = new ModuleInterest($company, $key, $this->clock->now());
                $this->rows->save($row);
            } else {
                \assert(null !== $row);
                $this->rows->remove($row);
            }
            $this->audit->record(new AuditEntry(ManageModules::ENTITY_TYPE, $row->getId(), $interested ? self::RECORDED : self::WITHDRAWN, $actorUserId, ['key' => $key], $companyId));

            return $interested;
        });
    }

    /** @return list<ModuleDemand> every planned module, the most asked for first, then by key */
    public function demand(): array
    {
        $counts = [];
        foreach ($this->rows->waiting() as $row) {
            $counts[$row->getKey()] = ($counts[$row->getKey()] ?? 0) + 1;
        }
        $demand = [];
        foreach ($this->catalog->all() as $manifest) {
            if (null !== $manifest->planned) {
                $demand[] = new ModuleDemand($manifest, $counts[$manifest->key] ?? 0);
            }
        }
        usort($demand, static fn (ModuleDemand $a, ModuleDemand $b) => [$b->companies, $a->manifest->key] <=> [$a->companies, $b->manifest->key]);

        return $demand;
    }

    /**
     * Tells each company waiting for a module that now ships, through the members who may switch it on, and marks the
     * wait told so a restart tells nobody again. Run at every start of the api, after the migrations. One company that
     * cannot be told keeps none of the others waiting, and fails the run once they are told.
     *
     * @return int how many companies' waits were told
     *
     * @throws \Throwable the first that could not be told, after the others were
     */
    public function announceArrivals(): int
    {
        $told = 0;
        $failed = null;
        foreach (\array_map(static fn (ModuleInterest $row): array => [$row->getKey(), $row->getCompany()->getId()], $this->rows->waiting()) as [$key, $companyId]) {
            $manifest = $this->catalog->get($key);
            // Still planned, or dropped from the plan altogether: nothing has arrived.
            if (null === $manifest || null !== $manifest->planned) {
                continue;
            }
            try {
                $told += $this->transactions->run(fn (): bool => $this->announce($manifest, $companyId)) ? 1 : 0;
            } catch (\Throwable $failure) {
                $failed ??= $failure;
                $this->failures->letGo($failure, 'The company {company} could not be told the module {module} arrived: {reason}', ['company' => $companyId->toRfc4122(), 'module' => $key]);
            }
        }
        if (null !== $failed) {
            throw $failed;
        }

        return $told;
    }

    /** Whether the company was told, its wait read again: it may have been withdrawn meanwhile. */
    private function announce(ModuleManifest $manifest, Uuid $companyId): bool
    {
        $row = $this->rows->ofKeyInCompany($manifest->key, $companyId);
        if (null === $row || $row->isAnnounced()) {
            return false;
        }
        $company = $row->getCompany();
        foreach ($this->memberships->ofCompany($companyId) as $membership) {
            if ($membership->getRole()->grants(self::PERMISSION)) {
                $this->notifications->publish(new Notification(
                    'user:'.$membership->getUser()->getId()->toRfc4122(),
                    self::ARRIVED,
                    ['module' => $manifest->key, 'label_key' => $manifest->labelKey, 'company' => $company->getName()],
                    $companyId->toRfc4122(),
                ));
            }
        }
        $row->announce($this->clock->now());
        $this->rows->save($row);

        return true;
    }

    public function auditActions(): array
    {
        return [
            self::RECORDED => new Recorded(ManageModules::ENTITY_TYPE, AuditScope::Company),
            self::WITHDRAWN => new Recorded(ManageModules::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
