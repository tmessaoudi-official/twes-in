<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Application;

use Symfony\Component\Uid\Uuid;

/**
 * The company the session is working in: set at login when the user has exactly one membership, changed by the
 * switcher, gone with the session. It says which company the screens open on, what a sign-in or a sign-out is recorded
 * under, and which company a permission asked with none named is judged in. The company a request acts for is never read
 * from here: it is the one its path names, which `CompanyGuard::companyForActing` checks and hands to the use case.
 */
interface CurrentCompany
{
    public function id(): ?Uuid;

    public function set(?Uuid $companyId): void;
}
