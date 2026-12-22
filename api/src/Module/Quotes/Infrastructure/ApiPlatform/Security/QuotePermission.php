<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Infrastructure\ApiPlatform\Security;

/**
 * The permissions behind every quotes endpoint: reading quotes, writing them, which covers drafting, sending,
 * recording the customer's answer and the files attached, and deleting a draft, its own so a role may write drafts
 * without deleting them. Invoicing one also asks invoice.write, since it drafts an invoice.
 */
final class QuotePermission
{
    public const string READ = 'quote.read';
    public const string WRITE = 'quote.write';
    public const string REMOVE = 'quote.remove';
}
