<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Infrastructure\ApiPlatform\Security;

/** The permissions behind every expenses endpoint: reading expenses, writing them, and deleting a draft or a schedule. */
final class ExpensePermission
{
    public const string READ = 'expense.read';
    public const string WRITE = 'expense.write';
    public const string REMOVE = 'expense.remove';
}
