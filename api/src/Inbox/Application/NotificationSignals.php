<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Inbox\Application;

/**
 * Rings the bell of a notification's open screens once its rows are there to read: said inside a unit of work, once
 * the outermost one commits, and never for one rolled back; said outside any unit (a scheduled run, a worker's
 * handler, a console command, whose rows were written as they went), at once. Best-effort, as a push is.
 */
interface NotificationSignals
{
    /** @param array<string, mixed> $data */
    public function ring(string $channel, array $data): void;
}
