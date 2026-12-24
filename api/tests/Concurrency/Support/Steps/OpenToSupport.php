<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Application\Support\ManageSupportAccess;
use App\Tenancy\Domain\Model\Company;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer i, the owner `owners[i]`, opens `company` to support for a day, its proof just given, and stays a moment before
 * it commits, so the other decides while this one's window is not yet seen.
 */
final class OpenToSupport implements RaceStep
{
    private const int LINGER_US = 500_000;

    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $ownerId = Uuid::fromString(RacerContext::mine($arguments, 'owners', $index));
        RacerContext::provedAgain($container, $ownerId);
        $company = $container->get(EntityManagerInterface::class)->find(Company::class, Rows::text($arguments['company'] ?? null)) ?? throw new \LogicException('No company to open.');
        $container->get(Transactions::class)->run(static function () use ($container, $company, $ownerId): void {
            $container->get(ManageSupportAccess::class)->grant($company, $ownerId, 24);
            usleep(self::LINGER_US);
        });

        return null;
    }
}
