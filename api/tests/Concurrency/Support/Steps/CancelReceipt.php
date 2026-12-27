<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Purchases\Application\PurchaseOrderWorkflow;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/** Every runner cancels the receipt `receipt` of the order `order`; the order's status after. */
final class CancelReceipt implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        return $container->get(PurchaseOrderWorkflow::class)->cancelReceipt(
            RacerContext::company($container, $arguments),
            Uuid::fromString(Rows::text($arguments['order'] ?? null)),
            Uuid::fromString(Rows::text($arguments['receipt'] ?? null)),
            true,
            null,
        )->getStatus()->value;
    }
}
