<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Closing;

use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Tenancy\Domain\Model\Company;

/**
 * Until when a closing may be taken back: the days the platform sets when it closes, kept with the company, so a change
 * of them since moves nothing its members were told. One reading for the use case that refuses a late reopening and for
 * the session, whose page offers « Rouvrir » until then.
 */
final readonly class ClosingTerms
{
    public function __construct(private ReadSetting $settings)
    {
    }

    /** What a company closing at this moment is given. */
    public function promised(\DateTimeImmutable $closedDownAt): \DateTimeImmutable
    {
        return $closedDownAt->modify(\sprintf('+%d days', $this->settings->integer(new SettingContext(), CompanyClosingSettings::REOPEN_DAYS)));
    }

    /** A closed company's terms, null while it works. */
    public function of(Company $company): ?ClosedDown
    {
        $reopenUntil = $this->reopenUntil($company);
        $retainUntil = $company->getRetainUntil();

        return null === $reopenUntil || null === $retainUntil ? null : new ClosedDown($retainUntil, $reopenUntil);
    }

    /** What it was given when it closed, or the platform's days for one closed before that was kept; null while it works. */
    public function reopenUntil(Company $company): ?\DateTimeImmutable
    {
        $closedDownAt = $company->getClosedDownAt();

        return null === $closedDownAt ? null : $company->getReopenUntil() ?? $this->promised($closedDownAt);
    }
}
