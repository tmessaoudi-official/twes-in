<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Uid\Uuid;

/**
 * What deleting records of one subject does to rows beyond them, said by the module that owns it in its own
 * `Infrastructure/Records/`: a customer's main contact deleted hands that role to the next. It runs inside the delete's
 * transaction while the records still stand, before they are copied, and notes what it changes under the removal
 * through `MergeChanges`, so the restore, through `RemovalRestored`, can read it back; a refusal leaves nothing done.
 */
#[AutoconfigureTag('app.record.removal_effects')]
interface RemovalEffects
{
    /** The subject whose deletes this answers. */
    public function subject(): string;

    /**
     * Before the records are copied and taken, while each stands as itself, already locked by the delete.
     *
     * @param non-empty-list<Uuid> $ids
     */
    public function removing(Uuid $companyId, Uuid $removalId, array $ids): void;
}
