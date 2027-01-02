<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Application\OrderedGoods;
use App\Module\Inventory\Domain\Repository\StockMovementRepository;
use App\Module\Inventory\Domain\ValueObject\ReceiptDocument;
use App\Records\Application\Merge\MergeActor;
use App\Records\Application\Merge\MergeRecords;
use App\Records\Application\RecordCatalogue;
use App\Records\Application\RestoreRecords;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Of three goods, `low`, `middle` and `high` as their ids sort, racer 1 merges the first two into the third, as
 * « Fusionner » does after the step-up, or, `undoing` that merge, takes it back; racer 0 meanwhile receives a delivery of
 * the last two at `place` (of the third alone once the others are merged away), holding the first of its own before
 * racer 1 begins and the rest, the products' own rows among them, only once racer 1 waits.
 */
final class CarryMergedStockWhileReceiving implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $id = static fn (string $key): Uuid => Uuid::fromString(Rows::text($arguments[$key] ?? null));
        $undoing = \is_string($arguments['undoing'] ?? null) ? Uuid::fromString($arguments['undoing']) : null;
        [$low, $middle, $high, $place, $actor, $signal] = [$id('low'), $id('middle'), $id('high'), $id('place'), $id('actor'), Rows::int($arguments['signal'] ?? null)];
        $connection = $container->get('doctrine.dbal.default_connection');
        if (1 === $index) {
            RacerContext::provedAgain($container, $actor);
            Signal::await($connection, $signal);
            if (null !== $undoing) {
                return $container->get(RestoreRecords::class)->handle($company, $undoing, $actor)->getId()->toRfc4122();
            }

            return self::merge($container, $company, $high, [$low, $middle], $actor)->toRfc4122();
        }
        $received = null === $undoing ? [$middle, $high] : [$high];

        return $container->get(Transactions::class)->run(static function () use ($container, $connection, $company, $received, $place, $signal): int {
            $container->get(StockMovementRepository::class)->lockValueOf($received[0]);
            Signal::raise($connection, $signal);
            Signal::awaitAnotherBlocked($connection);
            $line = static fn (Uuid $product): OrderedGoods => new OrderedGoods(Uuid::v7(), $product, RacerContext::unitOf($container, $product), $place, '3', null, null, false);

            return \count($container->get(KeepStock::class)->receiveOrdered($company, \array_map($line, $received), new ReceiptDocument(), null, null));
        });
    }

    /** @param non-empty-list<Uuid> $merged */
    public static function merge(TestContainer $container, Company $company, Uuid $kept, array $merged, Uuid $actor): Uuid
    {
        return $container->get(MergeRecords::class)->handle(
            $company,
            $container->get(RecordCatalogue::class)->subject('product'),
            $kept->toRfc4122(),
            \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $merged),
            new MergeActor($actor, static fn (string $permission): bool => true),
        )->getId();
    }
}
