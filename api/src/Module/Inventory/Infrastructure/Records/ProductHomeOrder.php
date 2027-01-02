<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Records;

use App\Records\Application\Merge\MergeChanges;
use App\Shared\Infrastructure\Doctrine\Rows;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * The order of the places a product is kept at, in each establishment: from 0 without a gap or a twin, as
 * `KeepProductHomes` writes it, since the place at 0 is the main one. A merge or a delete of places moves rows without
 * reading their order, so what it leaves is numbered again here.
 */
final readonly class ProductHomeOrder
{
    public function __construct(private Connection $connection, private MergeChanges $changes)
    {
    }

    /**
     * @param list<Uuid> $productIds
     *
     * @return array<string, list<array{id: Uuid, establishment: string, location: string, position: int}>> each product's places in order, by product
     */
    public function of(Uuid $companyId, array $productIds): array
    {
        $homes = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT product_id::text AS product, id::text AS id, establishment_id::text AS establishment, location_id::text AS location, position FROM product_home_location WHERE company_id = :company AND product_id = ANY(CAST(:products AS uuid[])) ORDER BY position, created_at, id',
            ['company' => $companyId->toRfc4122(), 'products' => self::ids($productIds)],
        ) as $row) {
            $homes[Rows::text($row['product'])][] = ['id' => Uuid::fromString(Rows::text($row['id'])), 'establishment' => Rows::text($row['establishment']), 'location' => Rows::text($row['location']), 'position' => Rows::int($row['position'])];
        }

        return $homes;
    }

    /**
     * @param list<Uuid> $locationIds
     *
     * @return list<Uuid> the products kept at any of these places
     */
    private function keptAt(Uuid $companyId, array $locationIds): array
    {
        return \array_map(static fn (mixed $id): Uuid => Uuid::fromString(Rows::text($id)), $this->connection->fetchFirstColumn(
            'SELECT DISTINCT product_id::text FROM product_home_location WHERE company_id = :company AND location_id = ANY(CAST(:locations AS uuid[])) ORDER BY 1',
            ['company' => $companyId->toRfc4122(), 'locations' => self::ids($locationIds)],
        ));
    }

    /**
     * Numbers again the places of these products, whatever moved them.
     *
     * @param list<Uuid> $productIds
     */
    public function close(Uuid $companyId, array $productIds): void
    {
        foreach ($this->of($companyId, $productIds) as $homes) {
            $this->number($companyId, $homes);
        }
    }

    /**
     * The places these products keep once the ones at `$leaving` have gone, whose rank is then another.
     *
     * @param list<Uuid> $leaving
     *
     * @return list<array{Uuid, int}> each one's id and its rank
     */
    public function without(Uuid $companyId, array $leaving): array
    {
        $gone = self::named($leaving);
        $ranks = [];
        foreach ($this->of($companyId, $this->keptAt($companyId, $leaving)) as $homes) {
            $ranks = [...$ranks, ...self::ranks(array_values(array_filter($homes, static fn (array $home): bool => !isset($gone[$home['location']]))))];
        }

        return $ranks;
    }

    /**
     * Gives the places come back the rank they were copied with, the others making room; but a place made the main one
     * by a person since, not by the delete, stays the main one.
     *
     * @param list<Uuid>          $locationIds
     * @param array<string, true> $handedTo    the places the delete itself made the main one, by id
     */
    public function takeBack(Uuid $companyId, array $locationIds, array $handedTo): void
    {
        $back = self::named($locationIds);
        foreach ($this->of($companyId, $this->keptAt($companyId, $locationIds)) as $homes) {
            $order = [];
            foreach ($homes as $home) {
                if (!isset($back[$home['location']])) {
                    $order[$home['establishment']][] = $home;
                }
            }
            $first = \array_map(static fn (array $staying): int => isset($handedTo[$staying[0]['id']->toRfc4122()]) ? 0 : 1, $order);
            // Lowest rank first, so that each finds the ones before it already in their place.
            foreach ($homes as $home) {
                if (isset($back[$home['location']])) {
                    $order[$home['establishment']] ??= [];
                    array_splice($order[$home['establishment']], $home['position'] + ($first[$home['establishment']] ?? 0), 0, [$home]);
                }
            }
            $this->number($companyId, array_merge(...array_values($order)));
        }
    }

    /** @param list<array{id: Uuid, establishment: string, location: string, position: int}> $homes one product's, in the order wanted */
    private function number(Uuid $companyId, array $homes): void
    {
        foreach (self::ranks($homes) as [$id, $position]) {
            // A rank given again is nobody's change: a merge that brought the place still takes it back as it moved it.
            $this->changes->rewriting($companyId, 'product_home_location', 'position', $id, (string) $position);
            $this->connection->executeStatement(
                'UPDATE product_home_location SET position = :position WHERE id = :id AND company_id = :company',
                ['position' => $position, 'id' => $id->toRfc4122(), 'company' => $companyId->toRfc4122()],
            );
        }
    }

    /**
     * @param list<array{id: Uuid, establishment: string, location: string, position: int}> $homes one product's, in the order wanted
     *
     * @return list<array{Uuid, int}> those whose rank in their establishment is another than the one they hold
     */
    private static function ranks(array $homes): array
    {
        $ranks = $next = [];
        foreach ($homes as $home) {
            $position = $next[$home['establishment']] ?? 0;
            $next[$home['establishment']] = $position + 1;
            if ($position !== $home['position']) {
                $ranks[] = [$home['id'], $position];
            }
        }

        return $ranks;
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return array<string, true>
     */
    private static function named(array $ids): array
    {
        return array_fill_keys(\array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids), true);
    }

    /** @param list<Uuid> $ids */
    private static function ids(array $ids): string
    {
        return '{'.implode(',', \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids)).'}';
    }
}
