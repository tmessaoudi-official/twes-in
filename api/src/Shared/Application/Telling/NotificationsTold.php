<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application\Telling;

use Symfony\Component\Uid\Uuid;

/**
 * Whom a notice about one record reached. A notice cannot be taken back, its mail having left: once what it said is no
 * longer true, the one following it goes to exactly those who read the first.
 */
interface NotificationsTold
{
    /**
     * @param Uuid|null             $companyId the company the notice was about, null for one about no company
     * @param array<string, scalar> $about     the payload's fields naming the record, each with the value it holds
     * @param bool                  $unread    only those who have not read it yet
     *
     * @return list<Uuid> the people told this kind about that record, each once
     */
    public function toldOf(string $type, ?Uuid $companyId, array $about, bool $unread = false): array;
}
