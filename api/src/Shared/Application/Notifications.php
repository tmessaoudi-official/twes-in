<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application;

/**
 * What a use case tells a person, or a company's members. The Inbox context keeps it as a row of each reader's
 * notification centre and rings their bell; a use case names neither the centre nor the wire.
 */
interface Notifications
{
    public function publish(Notification $notification): void;
}
