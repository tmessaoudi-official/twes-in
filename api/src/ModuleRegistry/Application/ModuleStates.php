<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ModuleRegistry\Application;

use App\ModuleRegistry\Domain\Repository\ModuleStateRepository;
use Symfony\Component\Uid\Uuid;

/**
 * Which modules a company has on. A module the company never switched is on: plans will gate modules once the
 * licensing module exists (docs/SPEC.md § 3 Modules), and until then every company has all of them. A key no module
 * declares is never on.
 */
final readonly class ModuleStates
{
    public function __construct(private ModuleCatalog $catalog, private ModuleStateRepository $states)
    {
    }

    public function isEnabled(Uuid $companyId, string $key): bool
    {
        $manifest = $this->catalog->get($key);
        if (null === $manifest || null !== $manifest->planned) {
            return false;
        }

        return $this->states->ofKeyInCompany($key, $companyId)?->isEnabled() ?? true;
    }

    /** @return list<string> in key order */
    public function enabledKeys(Uuid $companyId): array
    {
        $switched = [];
        foreach ($this->states->ofCompany($companyId) as $state) {
            $switched[$state->getKey()] = $state;
        }

        return array_values(\array_map(
            static fn (ModuleManifest $manifest) => $manifest->key,
            // A planned module is never on: with no row stored it would otherwise read as on, and light its navigation up.
            array_filter($this->catalog->all(), static fn (ModuleManifest $manifest) => null === $manifest->planned && (($switched[$manifest->key] ?? null)?->isEnabled() ?? true)),
        ));
    }
}
