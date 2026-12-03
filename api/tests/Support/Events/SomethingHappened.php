<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support\Events;

use App\Shared\Domain\Event\DomainEvent;
use Symfony\Component\Uid\Uuid;

/** A domain event no context raises, so a test chooses its listeners. */
final readonly class SomethingHappened implements DomainEvent
{
    public function __construct(public string $what, public ?Uuid $companyId = null)
    {
    }
}
