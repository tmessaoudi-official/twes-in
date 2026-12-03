<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support\Events;

/** A listener that always fails, as one whose storage is down: a method of an object, so the outbox can name it. */
final class FailingListener
{
    public function __construct(private readonly string $why)
    {
    }

    public function onEvent(): never
    {
        throw new \RuntimeException($this->why);
    }
}
