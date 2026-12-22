<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Application\Member\ChangeMemberRole;
use App\Tenancy\Application\Member\RemoveMember;
use App\Tenancy\Domain\Model\Role;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer i, the owner `actors[i]` of `company`, makes `targets[i]` an administrator, or removes them (`remove`), and
 * stays a moment before it commits, so the other decides while this one's change is not yet seen. What a request reads
 * before the change, whether its actor may do it, is read first here too.
 */
final class LowerOrRemoveAnOwner implements RaceStep
{
    private const int LINGER_US = 500_000;

    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = Uuid::fromString(Rows::text($arguments['company'] ?? null));
        $actor = Uuid::fromString(RacerContext::mine($arguments, 'actors', $index));
        $target = Uuid::fromString(RacerContext::mine($arguments, 'targets', $index));
        $remove = true === ($arguments['remove'] ?? null);
        if ($remove) {
            $container->get(RemoveMember::class)->assertMayRemove($company, $target, $actor);
        } else {
            $container->get(ChangeMemberRole::class)->assertMayChange($company, $target, Role::ADMIN, $actor);
        }
        $container->get(Transactions::class)->run(static function () use ($container, $company, $actor, $target, $remove): void {
            if ($remove) {
                $container->get(RemoveMember::class)->handle($company, $target, $actor);
            } else {
                $container->get(ChangeMemberRole::class)->handle($company, $target, Role::ADMIN, $actor);
            }
            usleep(self::LINGER_US);
        });

        return null;
    }
}
