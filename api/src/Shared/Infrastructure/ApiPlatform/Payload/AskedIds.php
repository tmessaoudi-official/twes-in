<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Infrastructure\ApiPlatform\Payload;

use ApiPlatform\Metadata\Operation;
use App\Shared\Application\ListLimits;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use Symfony\Component\Uid\Uuid;

/**
 * The records a question names by id (`ids[]`): every one of them is answered, or the question is refused with the most
 * it may name. Cutting the list to its first few answered a document of twenty-five products as if five were gone.
 */
final readonly class AskedIds
{
    public function __construct(private ListLimits $limits)
    {
    }

    /**
     * @param string $list the list family whose limit holds the ids: a lookup's, or a selection's for an action on it
     *
     * @return list<Uuid>
     */
    public function of(Operation $operation, string $key = 'ids', string $list = ListLimits::LOOKUP_IDS): array
    {
        $ids = Paging::uuids($operation, $key);
        $most = $this->limits->most($list);
        if (\count($ids) > $most) {
            throw DomainRule::refused($key, \sprintf('One question names at most %d records.', $most), 'selection_count', ['max' => $most]);
        }

        return $ids;
    }
}
