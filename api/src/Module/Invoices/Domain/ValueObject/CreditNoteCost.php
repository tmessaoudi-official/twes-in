<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Domain\ValueObject;

/**
 * Which cost a credit note's line freezes when issued (credit_note.cost): the product's cost as it stands then, or the
 * cost the invoice line it gives back froze, so a whole sale credited gives back its margin exactly. Only margin reads it.
 */
enum CreditNoteCost: string
{
    case AtIssue = 'at_issue';
    case AsCredited = 'as_credited';
}
