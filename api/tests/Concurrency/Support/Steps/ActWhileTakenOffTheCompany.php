<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Application\Invitation\InviteRequest;
use App\Tenancy\Application\Invitation\InviteToCompany;
use App\Tenancy\Application\Member\RemoveMember;
use App\Tenancy\Domain\Model\Role;
use App\Tests\Concurrency\Support\RaceStep;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0, the owner `owner` of `company`, takes its administrator `admin` off it and stays a moment before it commits;
 * racer 1 is that administrator, whom the company's door let in before, removing `target` or inviting somebody.
 */
final class ActWhileTakenOffTheCompany implements RaceStep
{
    private const int LINGER_US = 700_000;
    private const int BEHIND_US = 250_000;

    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $id = static fn (string $key): Uuid => Uuid::fromString(Rows::text($arguments[$key] ?? null));
        [$company, $owner, $admin, $target] = [$id('company'), $id('owner'), $id('admin'), $id('target')];
        if (0 === $index) {
            $container->get(Transactions::class)->run(static function () use ($container, $company, $owner, $admin): void {
                $container->get(RemoveMember::class)->handle($company, $admin, $owner);
                usleep(self::LINGER_US);
            });

            return null;
        }
        $invitation = new InviteRequest($company, 'joiner@twes.local', Role::MEMBER);
        if (true === ($arguments['invite'] ?? null)) {
            $container->get(InviteToCompany::class)->assertMayInvite($invitation, $admin);
            usleep(self::BEHIND_US);
            $container->get(InviteToCompany::class)->handle($invitation, $admin);
        } else {
            $container->get(RemoveMember::class)->assertMayRemove($company, $target, $admin);
            usleep(self::BEHIND_US);
            $container->get(RemoveMember::class)->handle($company, $target, $admin);
        }

        return null;
    }
}
