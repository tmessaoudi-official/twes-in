<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Company;

use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Application\Preset\IdentifierRules;
use App\Shared\Application\StoredContacts;
use App\Tenancy\Domain\Model\Company;

/**
 * What the company's own profile says « À vérifier », which carries no mark a person could take off: its contact as
 * `StoredContacts::toCheck` judges it, and `identifiers` while a registration number keeps a letter outside its part's
 * set where the preset answers « mark » for that part (docs/SPEC.md § 7, 2026-11-18 11:25, B75). The profile's page
 * and « À vérifier » read this one judge, so they cannot disagree; it stays until the number changes.
 */
final readonly class ProfileToCheck
{
    public const string IDENTIFIERS = 'identifiers';

    public function __construct(private StoredContacts $contacts, private FiscalPresets $presets)
    {
    }

    /** @return list<'email'|'phone'|'phone_outside_ranges'|'identifiers'> */
    public function of(Company $company): array
    {
        $profile = $company->getProfile();
        $fields = $this->contacts->toCheck($profile->email, $profile->phone, $company->getCountryCode());
        $preset = $this->presets->get($company->getFiscalPreset());
        if ([] !== IdentifierRules::doubts($preset, $profile->identifiers, IdentifierRules::COMPANY)) {
            $fields[] = self::IDENTIFIERS;
        }

        return $fields;
    }
}
