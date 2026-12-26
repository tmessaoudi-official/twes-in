<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Inventory\Application\KeepStock;
use App\Module\Products\Application\ManageProducts;
use App\Module\Products\Application\ProductInput;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\ValueObject\ProductTracking;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/** Racer 0 has the product `product`, never moved, followed by lots; racer 1 receives some of it at `location`, naming no lot. */
final class FollowByLotsWhileReceiving implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $id = Uuid::fromString(Rows::text($arguments['product'] ?? null));

        return Signal::overlapping($container, $index, Rows::int($arguments['signal'] ?? null), static function () use ($container, $company, $id): string {
            $product = $container->get(EntityManagerInterface::class)->find(Product::class, $id) ?? throw new \LogicException('The race names no product of the stress database.');
            $container->get(ManageProducts::class)->revise($company, $id, new ProductInput($product->getReference(), $product->getDetails(), $product->getUnit()->getId(), null, [], true, tracking: ProductTracking::Lot), null);

            return 'followed by lots';
        }, static fn (): string => $container->get(KeepStock::class)->receive($company, $id, Uuid::fromString(Rows::text($arguments['location'] ?? null)), '1', null)->getId()->toRfc4122());
    }
}
