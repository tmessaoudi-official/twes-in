<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\Validation;

use App\Shared\Application\ListLimits;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** The limits as `app.list_limits` writes them, each checked at start. */
final readonly class ParameterListLimits implements ListLimits
{
    /**
     * The lowest limit a list may be given where the web relies on it: the web asks for records by id a hundred at a
     * time (`IDS_PER_QUESTION`, web/src/app/shared/form/pick-api.ts, held equal by `ListLimitsTest`), so a lower limit
     * would refuse the screens' own questions. A selection is made within one list page, at most the API's
     * `pagination_maximum_items_per_page` (held equal by `ListLimitTest`), so a lower limit would refuse a whole page
     * selected.
     */
    public const array FLOORS = [ListLimits::LOOKUP_IDS => 100, ListLimits::SELECTION => 100];

    /** @param array<string, int> $limits */
    public function __construct(#[Autowire(param: 'app.list_limits')] private array $limits)
    {
        foreach ($limits as $list => $most) {
            $floor = self::FLOORS[$list] ?? 1;
            if ($most < $floor) {
                throw new \LogicException(\sprintf('app.list_limits gives %s a limit of %d: it holds at least %d.', $list, $most, $floor));
            }
        }
    }

    public function most(string $list): int
    {
        return $this->limits[$list] ?? throw new \LogicException(\sprintf('app.list_limits names no limit for %s.', $list));
    }
}
