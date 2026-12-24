<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application;

use App\Module\Invoices\Domain\ValueObject\OperationCategory;

/**
 * What issuing a draft now would give it, said before it is done: its number and, where the law asks, its operations and
 * the taxes that would print no exemption.
 */
final readonly class IssuePreview
{
    /**
     * @param OperationCategory|null $operations            null where the law asks none, or when nothing says what they are yet
     * @param list<string>           $taxesWithoutExemption the VATs at 0 % it carries that say no provision exempting them;
     *                                                      none where the law asks for no such reference
     */
    public function __construct(public string $number, public ?OperationCategory $operations, public array $taxesWithoutExemption = [])
    {
    }
}
