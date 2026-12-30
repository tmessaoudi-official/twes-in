<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Expenses\Application\ExpenseInput;
use App\Module\Expenses\Application\ManageExpenses;
use App\Module\Expenses\Domain\Repository\ExpenseRepository;
use App\Module\Expenses\Domain\ValueObject\ExpenseDetails;
use App\Module\Products\Application\ManageProducts;
use App\Module\Products\Application\ProductInput;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Module\Vendors\Application\ManageVendors;
use App\Module\Vendors\Application\VendorInput;
use App\Module\Vendors\Domain\Repository\VendorRepository;
use App\Module\Vendors\Domain\ValueObject\VendorProfile;
use App\Records\Application\Merge\MergeActor;
use App\Records\Application\Merge\MergeRecords;
use App\Records\Application\RecordCatalogue;
use App\Records\Application\RemoveRecords;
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
 * Racer 0 saves what is filed under a category, the `filed` row of the table `holder` (an expense, a product, a vendor),
 * into the category `kept`: it holds its row, as every save does, and names the other category once racer 1 waits. Racer 1
 * makes the category go meanwhile, as `act` says: `merge`d into `kept`, `delete`d with it, or an earlier `merge` undone.
 */
final class FileWhileItsCategoryGoes implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $id = static fn (string $key): Uuid => Uuid::fromString(Rows::text($arguments[$key] ?? null));
        $connection = $container->get('doctrine.dbal.default_connection');
        $signal = Rows::int($arguments['signal'] ?? null);
        if (1 === $index) {
            RacerContext::provedAgain($container, $id('actor'));
            Signal::await($connection, $signal);

            return self::gone($container, $company, $arguments, $id('actor'));
        }

        return $container->get(Transactions::class)->run(static function () use ($container, $connection, $company, $id, $signal, $arguments): string {
            $save = self::holding($container, $company, Rows::text($arguments['holder'] ?? null), $id('filed'), $id('kept'));
            Signal::raise($connection, $signal);
            Signal::awaitAnotherBlocked($connection);

            return $save($id('actor'))->toRfc4122();
        });
    }

    /** @param array<string, mixed> $arguments */
    public static function gone(TestContainer $container, Company $company, array $arguments, Uuid $actor): string
    {
        $subject = $container->get(RecordCatalogue::class)->subject(Rows::text($arguments['subject'] ?? null));

        $done = match ($arguments['act'] ?? null) {
            'merge' => $container->get(MergeRecords::class)->handle($company, $subject, $arguments['kept'] ?? null, [$arguments['merged'] ?? null], new MergeActor($actor, static fn (string $permission): bool => true)),
            'delete' => $container->get(RemoveRecords::class)->handle($company, $subject, [$arguments['merged'] ?? null, $arguments['kept'] ?? null], $actor),
            'undo' => $container->get(RestoreRecords::class)->handle($company, Uuid::fromString(Rows::text($arguments['merge'] ?? null)), $actor),
            default => throw new \LogicException('A category goes by a merge, a delete or a merge undone.'),
        };

        return $done->getId()->toRfc4122();
    }

    /** @return \Closure(Uuid): Uuid the save itself, once its row is held, by the person given */
    private static function holding(TestContainer $container, Company $company, string $holder, Uuid $filed, Uuid $kept): \Closure
    {
        if ('expense' === $holder) {
            $expense = $container->get(ExpenseRepository::class)->lockedOfIdInCompany($filed, $company->getId()) ?? throw new \LogicException('The race files no expense.');

            return static fn (Uuid $actor): Uuid => $container->get(ManageExpenses::class)->revise($company, $filed, new ExpenseInput(new ExpenseDetails($expense->getDate(), 'Loyer'), [['amountNet' => '500', 'taxComponentIds' => []]], categoryId: $kept), $actor)->getId();
        }
        if ('product' === $holder) {
            $product = $container->get(ProductRepository::class)->lockedOfIdInCompany($filed, $company->getId()) ?? throw new \LogicException('The race files no product.');

            return static fn (Uuid $actor): Uuid => $container->get(ManageProducts::class)->revise($company, $filed, new ProductInput($product->getReference(), $product->getDetails(), $product->getUnit()->getId(), $kept, [], true), $actor)->getId();
        }
        $vendor = $container->get(VendorRepository::class)->lockedOfIdInCompany($filed, $company->getId()) ?? throw new \LogicException('The race files no vendor.');

        return static fn (Uuid $actor): Uuid => $container->get(ManageVendors::class)->revise($company, $filed, new VendorInput($vendor->getNumber(), new VendorProfile('Sotumag', defaultExpenseCategoryId: $kept), true), $actor)->getId();
    }
}
