<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Records;

use App\Records\Application\Merge\MergeActor;
use App\Records\Application\Merge\MergeChanges;
use App\Records\Application\Merge\MergeEffects;
use Symfony\Component\Uid\Uuid;

/**
 * A product has one main place in each establishment, so the places that join those of the product kept come after its
 * own, each merged away product's in its own order; where the product kept has none there, the first of theirs is the
 * main one. The ranks are noted under the merge, so undoing it gives each product its own order back.
 */
final readonly class ProductHomeMerges implements MergeEffects
{
    public function __construct(private ProductHomeOrder $order, private MergeChanges $changes)
    {
    }

    public function subject(): string
    {
        return 'product';
    }

    /** The places that move are counted with the rows; which one is the main one depends on the product kept. */
    public function previewing(Uuid $companyId, array $ids, MergeActor $actor): array
    {
        return [];
    }

    public function refusing(Uuid $companyId, Uuid $keptId, array $mergedIds, MergeActor $actor): void
    {
        // Places always join: a merge is never refused over where the goods are kept.
    }

    public function holding(Uuid $companyId, Uuid $keptId, array $mergedIds): void
    {
        // A place is written under its product's row, which the merge holds: nothing comes before it.
    }

    public function merging(Uuid $companyId, Uuid $mergeId, Uuid $keptId, array $mergedIds, MergeActor $actor, \DateTimeImmutable $at): void
    {
        $homes = $this->order->of($companyId, [$keptId, ...$mergedIds]);
        $held = $next = [];
        foreach ([$keptId, ...$mergedIds] as $productId) {
            foreach ($homes[$productId->toRfc4122()] ?? [] as $home) {
                // A place already among the kept product's is dropped as a twin, and comes back with the rank it has.
                if (isset($held[$home['location']])) {
                    continue;
                }
                $held[$home['location']] = true;
                $position = $next[$home['establishment']] ?? 0;
                $next[$home['establishment']] = $position + 1;
                $this->changes->set($companyId, $mergeId, 'product_home_location', 'position', [$home['id']], (string) $position);
            }
        }
    }

    public function beforeUnmerging(Uuid $companyId, Uuid $mergeId, Uuid $keptId): void
    {
        // No index holds one main place, so nothing is in the way of the places going back.
    }

    /** What was changed of the places since the merge may leave a product with none first, or two. */
    public function unmerging(Uuid $companyId, Uuid $mergeId, Uuid $keptId, array $mergedIds, ?Uuid $actorUserId, \DateTimeImmutable $at): void
    {
        $this->order->close($companyId, [$keptId, ...$mergedIds]);
    }
}
