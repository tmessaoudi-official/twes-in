<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ModuleRegistry\Domain\Repository;

use App\ModuleRegistry\Domain\Model\ModuleState;
use Symfony\Component\Uid\Uuid;

interface ModuleStateRepository
{
    /** @return list<ModuleState> the modules the company has switched, on or off */
    public function ofCompany(Uuid $companyId): array;

    /**
     * The same, read again once the company's switches are held until the transaction ends: whether a module may go on
     * or off depends on others, whose rows another switch would write.
     *
     * @return list<ModuleState>
     */
    public function lockedOfCompany(Uuid $companyId): array;

    public function ofKeyInCompany(string $key, Uuid $companyId): ?ModuleState;

    public function save(ModuleState $state): void;
}
