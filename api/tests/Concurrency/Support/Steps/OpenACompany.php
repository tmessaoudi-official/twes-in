<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Application\Company\CreateCompany;
use App\Tenancy\Application\Company\NewCompany;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;

/** Each racer opens a company named `name`. */
final class OpenACompany implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $open = static fn (): string => $container->get(CreateCompany::class)->handle(new NewCompany(Rows::text($arguments['name'] ?? null), 'TN', null, null, null), null)->getId()->toRfc4122();

        return Signal::overlapping($container, $index, Rows::int($arguments['signal'] ?? null), $open, $open);
    }
}
