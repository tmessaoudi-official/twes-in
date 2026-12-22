<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application;

/**
 * Real-time delivery: what a use case tells a person or a company, said without naming the transport that carries it.
 */
interface Notifications
{
    public function publish(Notification $notification): void;
}
