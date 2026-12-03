<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support\Events;

/** Keeps what it heard, by either of two methods, so a test can register it twice as two listeners. */
final class RecordingListener
{
    /** @var list<string> */
    public array $heard = [];

    public function onHappened(SomethingHappened $event): void
    {
        $this->heard[] = $event->what;
    }

    public function alsoOnHappened(SomethingHappened $event): void
    {
        $this->heard[] = $event->what;
    }
}
