<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Approval;

/** Which of an operator's decisions an owner is told of, each in its own words. */
enum CompanyDecision: string
{
    /** Opened for the first time. */
    case Approved = 'approved';
    /** Opened again after a suspension. */
    case Restored = 'restored';
    /** Closed after it was open, or the reason of that suspension said anew. */
    case Suspended = 'suspended';
    /** Never opened, and not accepted, or the reason of that refusal said anew. */
    case Refused = 'refused';
}
