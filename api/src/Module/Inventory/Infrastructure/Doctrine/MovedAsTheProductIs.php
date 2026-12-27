<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Doctrine;

use App\Module\Inventory\Application\ProductsAsRead;
use App\Module\Inventory\Domain\Model\StockMovement;
use App\Shared\Infrastructure\Doctrine\Meeting\ChangedMeanwhile;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Keeps a stock movement and a change of its product's unit, kind or tracking from missing each other. Those three stay
 * what they are once stock moved, which a save of the product asks while it holds the product's row; the first movement
 * of a product, decided meanwhile on the row as it was, would pass its foreign key and leave, say, goods with no lot on
 * a product now followed by lots, which nothing could put right. Each product a flush moves is held as that foreign key
 * is about to hold it, which waits for the save, and one changed since it was read refuses the movement, which is sent
 * again. Read from what is flushed, so every way of moving stock is held, a new one included. After
 * `NothingUnderAnAlias`, which holds the same rows in the same order.
 */
#[AsDoctrineListener(event: Events::onFlush, priority: -10)]
final readonly class MovedAsTheProductIs
{
    public function __construct(private ProductsAsRead $products)
    {
    }

    /** @throws ChangedMeanwhile */
    public function onFlush(OnFlushEventArgs $event): void
    {
        $work = $event->getObjectManager()->getUnitOfWork();
        $moved = [];
        foreach ($work->getScheduledEntityInsertions() as $entity) {
            if (!$entity instanceof StockMovement) {
                continue;
            }
            $product = $entity->getProduct();
            // One written by the same flush is held by it already, or is nobody else's yet.
            if (!$work->isScheduledForInsert($product) && !$work->isScheduledForUpdate($product)) {
                $moved[$product->getId()->toRfc4122()] = $product;
            }
        }
        if ([] === $moved) {
            return;
        }
        $changed = $this->products->firstChanged($moved);
        if (null !== $changed) {
            throw new ChangedMeanwhile(\sprintf('The product %s was changed since this movement of it was decided.', $changed->getReference()));
        }
    }
}
