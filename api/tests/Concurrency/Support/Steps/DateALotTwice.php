<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Module\Inventory\Application\CorrectLotDate;
use App\Module\Inventory\Application\KeepStock;
use App\Module\Inventory\Application\Merge\CarryMergedStock;
use App\Module\Inventory\Domain\ValueObject\NamedLot;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0 gives `lot`, which has no date, the day `day`; racer 1 meanwhile receives more of it at `location` under `code`
 * naming `otherDay`, or, where `merged` names a product, carries that product's stock onto the lot's own, its lot of the
 * same code used by `otherDay`.
 */
final class DateALotTwice implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $text = static fn (string $key): string => Rows::text($arguments[$key] ?? null);
        $id = static fn (string $key): Uuid => Uuid::fromString($text($key));

        return Signal::overlapping(
            $container, $index, Rows::int($arguments['signal'] ?? null),
            static fn (): ?string => $container->get(CorrectLotDate::class)->correct($company, $id('lot'), new \DateTimeImmutable($text('day')), $id('actor'))->getExpiresOn()?->format('Y-m-d'),
            static fn (): string => isset($arguments['merged'])
                ? $container->get(Transactions::class)->run(static function () use ($container, $company, $id): string {
                    $container->get(CarryMergedStock::class)->carry($company->getId(), Uuid::v7(), $id('product'), [$id('merged')], true, $id('actor'));

                    return 'merged';
                })
                : $container->get(KeepStock::class)->receive($company, $id('product'), $id('location'), '1', null, new NamedLot($text('code'), new \DateTimeImmutable($text('otherDay'))))->getId()->toRfc4122(),
        );
    }
}
