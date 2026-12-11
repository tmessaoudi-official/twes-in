<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Domain\Exception;

/**
 * A list was asked to narrow itself by something that is no value of that filter: a status it has not, a day that is not
 * one. Said as `filter_refused` unless a refusal of its own says better, with what the screen needs to say it (a period
 * longer than the operator lets one file cover: `period_longest`, with its days).
 */
final class InvalidFilter extends \InvalidArgumentException
{
    /** @param array<string, int|string> $params */
    public function __construct(public readonly string $filter, string $reason, public readonly string $refusal = 'filter_refused', public readonly array $params = [])
    {
        parent::__construct(\sprintf('%s: %s', $filter, $reason));
    }
}
