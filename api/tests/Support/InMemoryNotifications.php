<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Shared\Application\Notification;
use App\Shared\Application\Notifications;
use App\Shared\Application\Telling\NotificationsTold;
use Symfony\Component\Uid\Uuid;

final class InMemoryNotifications implements Notifications, NotificationsTold
{
    /** @var list<Notification> */
    public array $published = [];

    public function publish(Notification $notification): void
    {
        $this->published[] = $notification;
    }

    /** Nobody reads here: every notice published is still unread. */
    public function toldOf(string $type, ?Uuid $companyId, array $about, bool $unread = false): array
    {
        $told = [];
        foreach ($this->published as $notification) {
            if ($notification->type === $type && $notification->companyId === $companyId?->toRfc4122() && $about === array_intersect_key($notification->payload, $about)) {
                $told[$notification->channel] = Uuid::fromString(substr($notification->channel, \strlen('user:')));
            }
        }

        return array_values($told);
    }
}
