<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Quotes\Application\QuoteWorkflow;
use App\Records\Application\RestoreRecords;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0 sends the quote `quote`, a draft a merge moved to the customer it kept, and keeps its transaction open
 * `lingerMs`; racer 1, halfway through, undoes that merge, `merge`: what it reads of the quote is decided only once the
 * send has committed, every time.
 */
final class UndoMergeWhileSending implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $actor = Uuid::fromString(Rows::text($arguments['actor'] ?? null));
        $linger = \is_int($arguments['lingerMs'] ?? null) ? $arguments['lingerMs'] : 0;
        if (0 === $index) {
            return $container->get(Transactions::class)->run(static function () use ($container, $company, $arguments, $actor, $linger): ?string {
                $number = $container->get(QuoteWorkflow::class)->send($company, Uuid::fromString(Rows::text($arguments['quote'] ?? null)), $actor)->getNumber();
                usleep(1000 * $linger);

                return $number;
            });
        }
        RacerContext::provedAgain($container, $actor);
        usleep(500 * $linger);

        return $container->get(RestoreRecords::class)->handle($company, Uuid::fromString(Rows::text($arguments['merge'] ?? null)), $actor)->getId()->toRfc4122();
    }
}
