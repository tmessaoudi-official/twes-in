<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application;

use App\Records\Application\Window\KeepsRemovalsUntil;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * A company's undo window as its deletes, merges and imports keep it, and as its session says it. Apart from
 * RecordsUndoSettings, which declares the setting: a declaration the catalog builds cannot itself read the catalog.
 */
final readonly class RecordsUndoWindow
{
    public function __construct(
        private ReadSetting $settings,
        #[Autowire(param: 'app.records.undoable_for')]
        private string $operatorWindow,
        /** @var iterable<KeepsRemovalsUntil> */
        #[AutowireIterator('app.record.removals_kept')]
        private iterable $keeping = [],
    ) {
    }

    /**
     * How long records deleted or merged away now are kept: the company's window, or longer while another undo still
     * offered may put back rows naming them, never past what the operator lets a copy be kept for.
     */
    public function keptFrom(Company $company, \DateTimeImmutable $now): \DateInterval
    {
        $seconds = $this->seconds($company);
        foreach ($this->keeping as $kept) {
            $until = $kept->until($company);
            if (null !== $until) {
                $seconds = max($seconds, min($until->getTimestamp() - $now->getTimestamp(), RecordsUndoSettings::secondsIn($this->operatorWindow)));
            }
        }

        return new \DateInterval('PT'.$seconds.'S');
    }

    /** The company's window, as an import and a file taken off a record keep it. */
    public function undoableFor(Company $company): \DateInterval
    {
        return new \DateInterval('PT'.$this->seconds($company).'S');
    }

    /** The same in seconds, as the screens say it. */
    public function seconds(Company $company): int
    {
        return RecordsUndoSettings::secondsOf($this->settings->integer(new SettingContext($company), RecordsUndoSettings::UNDOABLE_FOR), $this->operatorWindow);
    }
}
