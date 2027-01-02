<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\DataHealth\Application;

use App\Identity\Domain\Repository\UserRepository;
use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Tenancy\Application\Company\DemoCompanies;
use App\Tenancy\Domain\Repository\CompanyRepository;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Uid\Uuid;

/**
 * Runs every check the contexts declared (`DeclaresDataChecks`), over the whole database, and tells the platform's
 * operators of each check and company where something was found, once per run, so a run every night tells them every
 * night until it is mended. They are told the company and a count, never what the documents say: the detail stays
 * with whoever runs the check on the server. A demo sandbox is a made-up company a visitor may leave in any state, no
 * operator's concern, so what is found in one is left out.
 */
final readonly class RunDataChecks
{
    public const string NOTIFICATION_FAILED = 'data.check_failed';

    /** @var list<DeclaresDataChecks> */
    private array $declarations;

    /** @param iterable<DeclaresDataChecks> $declarations */
    public function __construct(
        #[AutowireIterator('app.data.checks')] iterable $declarations,
        private UserRepository $users,
        private CompanyRepository $companies,
        private Notifications $notifications,
        private DemoCompanies $demos,
    ) {
        $this->declarations = iterator_to_array($declarations, false);
    }

    /**
     * Every check's code, in the order they run.
     *
     * @return list<string>
     */
    public function checks(): array
    {
        $checks = [];
        foreach ($this->declarations as $declaration) {
            $checks = [...$checks, ...$declaration->dataChecks()];
        }

        return $checks;
    }

    /**
     * What every check finds, telling nobody.
     *
     * @return list<DataFinding>
     */
    public function findings(): array
    {
        return array_merge([], ...\array_map(static fn (CheckRun $run): array => $run->findings, $this->run()));
    }

    /**
     * Runs every check, telling nobody.
     *
     * @return list<CheckRun>
     */
    public function runQuietly(): array
    {
        return $this->run();
    }

    /**
     * Runs every check and tells the operators what was found.
     *
     * @return list<CheckRun>
     */
    public function handle(): array
    {
        $runs = $this->run();
        $this->tellOperators(array_merge([], ...\array_map(static fn (CheckRun $run): array => $run->findings, $runs)));

        return $runs;
    }

    /**
     * The translation key of a check's name, the same in the screen texts and the mails: an operator reads the check
     * by its name, the console by its code.
     */
    public static function labelKey(string $check): string
    {
        return 'data_checks.'.str_replace('.', '_', $check);
    }

    /**
     * Runs, on a backup restored beside the installation, the checks that hold there, telling nobody: what is found is
     * the restore's to report, by whoever runs it.
     *
     * @return list<CheckRun>
     */
    public function runOnACopy(): array
    {
        return $this->run($this->liveOnly());
    }

    /**
     * The checks a restored copy leaves out, in the order of their codes.
     *
     * @return list<string>
     */
    public function liveOnly(): array
    {
        $checks = [];
        foreach ($this->declarations as $declaration) {
            if ($declaration instanceof HoldsOnTheLiveInstallationOnly) {
                $checks = [...$checks, ...array_values(array_intersect($declaration->liveOnlyChecks(), $declaration->dataChecks()))];
            }
        }
        sort($checks);

        return $checks;
    }

    /**
     * A check that fails is a finding of its own, of no company: it is told like any other, since data nobody could read
     * is data nobody checked, and the checks after it still run.
     *
     * @param list<string> $leftOut
     *
     * @return list<CheckRun>
     */
    private function run(array $leftOut = []): array
    {
        $demos = array_flip(\array_map(static fn (Uuid $id): string => $id->toRfc4122(), $this->demos->all()));
        $runs = [];
        foreach ($this->declarations as $declaration) {
            foreach (array_diff($declaration->dataChecks(), $leftOut) as $check) {
                $started = hrtime(true);
                $findings = [];
                try {
                    foreach ($declaration->findings($check) as $finding) {
                        if (!isset($demos[$finding->companyId?->toRfc4122() ?? ''])) {
                            $findings[] = $finding;
                        }
                    }
                } catch (\Throwable $failure) {
                    $findings[] = new DataFinding($check, null, \sprintf('the check could not run to its end: %s, %s', $failure::class, $failure->getMessage()));
                }
                $runs[] = new CheckRun($check, $findings, (hrtime(true) - $started) / 1e9);
            }
        }

        return $runs;
    }

    /** @param list<DataFinding> $findings */
    private function tellOperators(array $findings): void
    {
        /** @var array<string, array{check: string, companyId: ?Uuid, count: int}> $groups */
        $groups = [];
        foreach ($findings as $finding) {
            $key = $finding->check.'|'.($finding->companyId?->toRfc4122() ?? '');
            $groups[$key] ??= ['check' => $finding->check, 'companyId' => $finding->companyId, 'count' => 0];
            ++$groups[$key]['count'];
        }
        if ([] === $groups) {
            return;
        }
        $operators = $this->users->platformOperators();
        foreach ($groups as $group) {
            $company = null === $group['companyId'] ? null : $this->companies->ofId($group['companyId'])?->getName();
            foreach ($operators as $operator) {
                $this->notifications->publish(new Notification(
                    'user:'.$operator->getId()->toRfc4122(),
                    self::NOTIFICATION_FAILED,
                    ['check' => $group['check'], 'label_key' => self::labelKey($group['check']), 'company' => $company ?? '—', 'count' => $group['count']],
                ));
            }
        }
    }
}
