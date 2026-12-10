<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\DataHealth\Application;

/**
 * Checks that hold only on the installation as it runs, not on a backup restored beside it: one reading beyond the
 * database (the stored bytes, which the api reads from the live volume, newer than the copy's rows), or measuring work
 * in flight against today's clock (a request the copy froze half done reads as one stopped). A shop's monthly check of
 * its restored copy (`app:data:check --restored-copy`, run by twes tick) leaves them out, or it would find them on every
 * shop every month.
 */
interface HoldsOnTheLiveInstallationOnly
{
    /**
     * The checks, among those this declaration names, that a restored copy leaves out.
     *
     * @return list<string>
     */
    public function liveOnlyChecks(): array;
}
