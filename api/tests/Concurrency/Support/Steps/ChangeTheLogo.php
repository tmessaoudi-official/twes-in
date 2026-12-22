<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Application\Company\CompanyLogo;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use App\Tests\Support\MakesPictures;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Two people change a company's logo at once, each by their own act of `acts`: `set` gives a new picture, `remove` takes
 * the logo off, `restore` puts back the one taken off before, `logo`. Each answers the logo its act left, by id.
 */
final class ChangeTheLogo implements RaceStep
{
    use MakesPictures;

    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $logo = $container->get(CompanyLogo::class);
        $act = static fn (): ?string => match (RacerContext::mine($arguments, 'acts', $index)) {
            'set' => $logo->set($company, \sprintf('logo-%d.png', $index), self::transparentPng(0 === $index ? 40 : 41, 20), null)->getId()->toRfc4122(),
            'restore' => $logo->restore($company, Uuid::fromString(Rows::text($arguments['logo'] ?? null)), null)?->getId()->toRfc4122(),
            'remove' => null === $logo->remove($company, null) ? 'nothing taken off' : null,
            default => throw new \LogicException('The race names no act on the logo.'),
        };

        return Signal::overlapping($container, $index, Rows::int($arguments['signal'] ?? null), $act, $act);
    }
}
