<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Expenses\Application\ManageExpenses;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0 records the expense `expense` in the books; racer 1 meanwhile changes its file `attachment`: `detach` takes it
 * off, `restore` puts it back.
 */
final class ChangeAnExpensesFiles implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $expense = Uuid::fromString(Rows::text($arguments['expense'] ?? null));
        $attachment = Uuid::fromString(Rows::text($arguments['attachment'] ?? null));
        $detach = 'detach' === ($arguments['act'] ?? null);
        $manage = $container->get(ManageExpenses::class);

        return Signal::overlapping(
            $container,
            $index,
            Rows::int($arguments['signal'] ?? null),
            static fn (): string => $manage->recordInBooks($company, $expense, null)->getStatus()->value,
            static function () use ($manage, $company, $expense, $attachment, $detach): null {
                $detach ? $manage->detach($company, $expense, $attachment, null) : $manage->restore($company, $expense, $attachment, null);

                return null;
            },
        );
    }
}
