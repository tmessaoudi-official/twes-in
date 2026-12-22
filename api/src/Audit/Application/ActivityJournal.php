<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Audit\Application;

use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use Symfony\Component\Uid\Uuid;

/** The journal as stored: one company's entries from a moment on, narrowed and paged. */
interface ActivityJournal
{
    /**
     * @param SaidInJournal $said the codes whose words hold the text searched for, beside the codes and names that do
     *
     * @return Page<ActivityEntry>
     */
    public function page(Uuid $companyId, ActivitySearch $search, SaidInJournal $said, \DateTimeImmutable $since, PageRequest $page): Page;
}
