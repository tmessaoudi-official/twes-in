<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application;

use App\Shared\Domain\Event\DomainEvent;

/**
 * Domain events (docs/SPEC.md § 3 Domain conventions): a use case publishes what its aggregates recorded inside its own
 * transaction, so each listener's run is stored with the change, and the worker runs it once the change is committed.
 */
interface DomainEvents
{
    public function publish(DomainEvent ...$events): void;
}
