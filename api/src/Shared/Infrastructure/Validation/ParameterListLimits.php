<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Validation;

use App\Shared\Application\ListLimits;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** The limits as `app.list_limits` writes them, each checked when the container is built (`ListLimitsBounds`). */
final readonly class ParameterListLimits implements ListLimits
{
    /**
     * The lowest limit a list may be given where the web relies on it: the web asks for records by id a hundred at a
     * time (`IDS_PER_QUESTION`, web/src/app/shared/form/pick-api.ts, held equal by `ListLimitTest`), so a lower limit
     * would refuse the screens' own questions. A selection is made within one list page, at most the API's
     * `pagination_maximum_items_per_page` (held equal by `ListLimitTest`), so a lower limit would refuse a whole page
     * selected.
     */
    public const array FLOORS = [ListLimits::LOOKUP_IDS => 100, ListLimits::SELECTION => 100];

    /** @param array<string, int> $limits */
    public function __construct(#[Autowire(param: ListLimitsBounds::LIMITS)] private array $limits)
    {
    }

    public function most(string $list): int
    {
        return $this->limits[$list] ?? throw new \LogicException(\sprintf('%s names no limit for %s.', ListLimitsBounds::LIMITS, $list));
    }
}
