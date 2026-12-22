<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\DeliveryNotes\Domain\ValueObject\DeliveredQuantity;
use App\Module\Inventory\Application\MoveStockForDeliveryNotes;
use App\Module\Products\Domain\Model\Product;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Every racer moves the stock of one and the same issued invoice, `source`, or returns what one credit note gives back
 * (`move: return`), or brings back what a cancelled delivery note took (`move: cancel`), as the worker does from the outbox, inside a
 * unit of work that stays open `lingerMs` after the move: a message handed over again while its first run still holds
 * the stock, or the replay command beside the worker. The racer behind has read « not moved yet » before the first one
 * committed, so only what the move asks again under the stock's locks keeps it from writing the goods out again, which
 * the movements' unique key refuses as a failure.
 */
final class MoveSaleStockAndLinger implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $product = $container->get(EntityManagerInterface::class)->find(Product::class, Uuid::fromString(Rows::text($arguments['product'] ?? null)));
        if (!$product instanceof Product) {
            throw new \LogicException('The race names no product of the stress database.');
        }
        $source = Uuid::fromString(Rows::text($arguments['source'] ?? null));
        $establishment = Uuid::fromString(Rows::text($arguments['establishment'] ?? null));
        $lines = [new DeliveredQuantity($product->getId(), '1', $product->getUnit()->getId())];
        $linger = $arguments['lingerMs'] ?? null;
        // `return`: `source` is a credit note giving back what the invoice `invoice` sold, as the worker returns it.
        // `cancel`: `source` is a validated delivery note whose goods come back as the worker brings them back.
        $kind = Rows::text($arguments['move'] ?? 'sale');
        $invoice = 'return' === $kind ? Uuid::fromString(Rows::text($arguments['invoice'] ?? null)) : null;

        return $container->get(Transactions::class)->run(static function () use ($container, $company, $source, $establishment, $lines, $linger, $invoice, $kind): int {
            $move = $container->get(MoveStockForDeliveryNotes::class);
            $said = match ($kind) {
                'cancel' => (static function () use ($move, $source, $company): array {
                    $move->cancelled($source, $company->getId());

                    return [];
                })(),
                'return' => $move->returned($source, $invoice ?? throw new \LogicException('A return names its invoice.'), $company->getId(), $lines)->leftOut,
                default => $move->invoiced($source, $company->getId(), $establishment, $lines),
            };
            usleep(1000 * (\is_int($linger) ? $linger : 0));

            return \count($said);
        });
    }
}
