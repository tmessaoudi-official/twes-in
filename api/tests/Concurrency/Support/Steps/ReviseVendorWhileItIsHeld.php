<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Vendors\Application\ManageVendors;
use App\Module\Vendors\Application\VendorInput;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0 saves the vendor `vendor` with the expense category `category` as its default one, as the vendor's page does.
 * Racer 1 holds the vendor's row, then, once the save waits, the category's, as a merge or a delete of categories does.
 */
final class ReviseVendorWhileItIsHeld implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $connection = $container->get('doctrine.dbal.default_connection');
        $signal = Rows::int($arguments['signal'] ?? null);
        [$vendor, $category] = [Rows::text($arguments['vendor'] ?? null), Rows::text($arguments['category'] ?? null)];
        if (0 === $index) {
            $company = RacerContext::company($container, $arguments);
            Signal::await($connection, $signal);

            return $container->get(ManageVendors::class)->revise($company, Uuid::fromString($vendor), new VendorInput('FRN-0001', new VendorProfile('Sotumag', defaultExpenseCategoryId: Uuid::fromString($category)), true), null)->getNumber();
        }

        return $container->get(Transactions::class)->run(static function () use ($connection, $signal, $vendor, $category): mixed {
            $connection->executeQuery('SELECT id FROM vendor WHERE id = ? FOR UPDATE', [$vendor]);
            Signal::raise($connection, $signal);
            Signal::awaitAnotherBlocked($connection);

            return $connection->fetchOne('SELECT id::text FROM expense_category WHERE id = ? FOR UPDATE', [$category]);
        });
    }
}
