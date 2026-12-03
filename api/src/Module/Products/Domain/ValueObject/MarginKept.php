<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Domain\ValueObject;

/**
 * What a price moved with its cost keeps (article.price_follow_keeps): the margin's rate, the price scaled by the cost's
 * move, or its amount, the price moved by what the cost moved.
 */
enum MarginKept: string
{
    case Rate = 'rate';
    case Amount = 'amount';
}
