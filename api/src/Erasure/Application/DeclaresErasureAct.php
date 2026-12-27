<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Erasure\Application;

use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Uid\Uuid;

/**
 * A part of « Effacer des données » that takes no row: its module writes something of its own instead, a stock counted
 * to zero, and takes it back when the erasure is undone. Nothing of it is in the erasure's copy, so what the undo needs
 * is found by the erasure's id in what was written. Declared in the module's own `Infrastructure/Erasure/`.
 */
#[AutoconfigureTag('app.erasure.acts')]
interface DeclaresErasureAct
{
    /** The part of the page it does, one of {@see ErasureCatalogue::PARTS}. */
    public function part(): string;

    /** The preview's word for what it would change. */
    public function counted(): string;

    /** The kind open screens reload on once it is done or taken back. */
    public function live(): string;

    /** How many it would change now, without touching anything. */
    public function count(Company $company): int;

    /**
     * Does it at once, inside the erasure's transaction.
     *
     * @return int how many it changed, as count() says it
     */
    public function erase(Company $company, Uuid $erasureId, Uuid $actorUserId): int;

    /**
     * Takes back what it did, all or nothing, inside the undo's transaction.
     *
     * @throws ErasureActNotUndone when something done since stands on it
     */
    public function undo(Company $company, Uuid $erasureId, Uuid $actorUserId): void;
}
