<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Products\Infrastructure\Records;

use App\Records\Application\Merge\MergeActor;
use App\Records\Application\Merge\MergeChanges;
use App\Records\Application\Merge\MergeEffects;
use App\Shared\Infrastructure\Doctrine\Rows;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * A product has one main photo at most, so the photos that join the gallery of the product kept bring no second one: the
 * kept product's own stays the main one, or, where it has none, the first merged away product's, in the order chosen.
 * They come after the photos already there, each product's in its own order. Both are noted under the merge, so undoing
 * it gives each gallery its main photo and its order back.
 */
final readonly class ProductPhotoMerges implements MergeEffects
{
    private const string PHOTO = 'product_photo';

    public function __construct(private Connection $connection, private MergeChanges $changes)
    {
    }

    public function subject(): string
    {
        return 'product';
    }

    /** The photos that move are counted with the rows; which one is the main one depends on the product kept. */
    public function previewing(Uuid $companyId, array $ids, MergeActor $actor): array
    {
        return [];
    }

    public function refusing(Uuid $companyId, Uuid $keptId, array $mergedIds, MergeActor $actor): void
    {
        // Galleries always join: a merge is never refused over photos.
    }

    public function holding(Uuid $companyId, Uuid $keptId, array $mergedIds): void
    {
        // A photo is written under its product's row, which the merge holds: nothing comes before it.
    }

    public function merging(Uuid $companyId, Uuid $mergeId, Uuid $keptId, array $mergedIds, MergeActor $actor, \DateTimeImmutable $at): void
    {
        $galleries = $this->galleries($companyId, [$keptId, ...$mergedIds]);
        $kept = $galleries[$keptId->toRfc4122()] ?? [];
        $hasMain = [] !== array_filter($kept, static fn (array $photo): bool => $photo['main']);
        $next = [] === $kept ? 0 : max(array_column($kept, 'position')) + 1;
        $demoted = [];
        foreach ($mergedIds as $mergedId) {
            foreach ($galleries[$mergedId->toRfc4122()] ?? [] as $photo) {
                if ($photo['main'] && $hasMain) {
                    $demoted[] = $photo['id'];
                }
                $hasMain = $hasMain || $photo['main'];
                $this->changes->set($companyId, $mergeId, self::PHOTO, 'position', [$photo['id']], (string) $next++);
            }
        }
        $this->changes->set($companyId, $mergeId, self::PHOTO, 'is_main', $demoted, 'false');
    }

    /**
     * A photo the merge made step down is its product's main one again, so another of that gallery made the main one
     * since steps down first, or the unique index would refuse the whole undo.
     */
    public function beforeUnmerging(Uuid $companyId, Uuid $mergeId, Uuid $keptId): void
    {
        $homes = \array_map(static fn (array $change): ?string => $change['from'], $this->changes->noted($companyId, $mergeId, self::PHOTO, 'product_id'));
        foreach (array_keys($this->changes->noted($companyId, $mergeId, self::PHOTO, 'is_main')) as $main) {
            $home = $homes[$main] ?? null;
            if (null === $home) {
                continue;
            }
            $beside = array_keys(array_filter($homes, static fn (?string $of, string $photo): bool => $photo !== $main && $of === $home, \ARRAY_FILTER_USE_BOTH));
            // Only where that photo is still in the gallery to take the role back, neither removed nor made the main one again.
            $this->connection->executeStatement(
                'UPDATE product_photo p SET is_main = false WHERE p.company_id = :company AND p.is_main AND p.removed_at IS NULL AND (p.product_id = CAST(:home AS uuid) OR (p.product_id = CAST(:kept AS uuid) AND p.id = ANY(CAST(:beside AS uuid[])))) AND EXISTS (SELECT 1 FROM product_photo m WHERE m.id = CAST(:main AS uuid) AND m.company_id = p.company_id AND m.product_id = CAST(:kept AS uuid) AND m.removed_at IS NULL AND NOT m.is_main)',
                ['company' => $companyId->toRfc4122(), 'home' => $home, 'kept' => $keptId->toRfc4122(), 'beside' => self::ids($beside), 'main' => $main],
            );
        }
    }

    /**
     * A gallery the undo leaves with photos and no main one, its own gone back or removed since, takes the one that was the
     * main one of the next product merged into it, else its first.
     */
    public function unmerging(Uuid $companyId, Uuid $mergeId, Uuid $keptId, array $mergedIds, ?Uuid $actorUserId, \DateTimeImmutable $at): void
    {
        $this->connection->executeStatement(
            'UPDATE product_photo SET is_main = true WHERE id IN (SELECT DISTINCT ON (p.product_id) p.id FROM product_photo p WHERE p.company_id = :company AND p.product_id = ANY(CAST(:products AS uuid[])) AND p.removed_at IS NULL AND NOT EXISTS (SELECT 1 FROM product_photo m WHERE m.product_id = p.product_id AND m.is_main AND m.removed_at IS NULL) ORDER BY p.product_id, array_position(CAST(:before AS uuid[]), p.id), p.position, p.created_at, p.id)',
            ['company' => $companyId->toRfc4122(), 'products' => self::ids(\array_map(static fn (Uuid $id): string => $id->toRfc4122(), [$keptId, ...$mergedIds])), 'before' => self::ids($this->changes->takenByOthers($companyId, $mergeId, $keptId, self::PHOTO, 'product_id', 'is_main', 'true'))],
        );
    }

    /**
     * @param list<Uuid> $productIds
     *
     * @return array<string, list<array{id: Uuid, position: int, main: bool}>> each product's gallery in its order, by product
     */
    private function galleries(Uuid $companyId, array $productIds): array
    {
        $galleries = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT product_id::text AS product, id::text AS photo, position, is_main FROM product_photo WHERE company_id = :company AND product_id = ANY(CAST(:products AS uuid[])) AND removed_at IS NULL ORDER BY position, created_at, id',
            ['company' => $companyId->toRfc4122(), 'products' => self::ids(\array_map(static fn (Uuid $id): string => $id->toRfc4122(), $productIds))],
        ) as $row) {
            $galleries[Rows::text($row['product'])][] = ['id' => Uuid::fromString(Rows::text($row['photo'])), 'position' => Rows::int($row['position']), 'main' => Rows::bool($row['is_main'])];
        }

        return $galleries;
    }

    /** @param list<string> $ids */
    private static function ids(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
