<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Invoices\Application\ManageInvoices;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Every racer copies the same invoice, in a unit of work of its own that stays open `lingerMs` after the copy is written:
 * a copy that does not wait for the one before it reads the delivery notes as they stood without it.
 */
final class CopyInvoiceAndLinger implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $text = static fn (string $key): Uuid => Uuid::fromString(Rows::text($arguments[$key] ?? null));
        $linger = Rows::int($arguments['lingerMs'] ?? null);

        return $container->get(Transactions::class)->run(static function () use ($container, $company, $text, $linger): string {
            $id = $container->get(ManageInvoices::class)->duplicate($company, $text('invoice'), $text('actor'))->getId()->toRfc4122();
            usleep(1000 * $linger);

            return $id;
        });
    }
}
