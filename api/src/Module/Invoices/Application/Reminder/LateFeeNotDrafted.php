<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application\Reminder;

/**
 * A late fee the company charges at a stage that could not be drafted: what stopped it (the sentence the bell and the
 * mail say is picked by it, `InvoiceNotificationKinds`), and the code it names, so the
 * people who issue invoices are told the fee they expect is missing and why, never left reading the stage as one that
 * charges nothing.
 */
final class LateFeeNotDrafted extends \RuntimeException
{
    /** The unit a fee counts in is gone from the company. */
    public const string UNIT_MISSING = 'unit_missing';
    /** A tax named for the fee's line was retired since. */
    public const string TAX_RETIRED = 'tax_retired';
    /** The draft itself was refused by an invoice's rules; the code is the refusal's, which no sentence writes: it is no word. */
    public const string REFUSED = 'refused';

    /**
     * @param string $named the unit's or the tax's code, or the reason the draft was refused with (never `$code`: a promoted
     *                      readonly `$code` redeclares `\Exception::$code`, a fatal at class load)
     * @param string $fee   what the stage charges, as a decimal string
     */
    public function __construct(public readonly string $reason, public readonly string $named, public readonly string $fee)
    {
        parent::__construct(\sprintf('The late fee of %s was not drafted: %s (%s).', $fee, $reason, $named));
    }
}
