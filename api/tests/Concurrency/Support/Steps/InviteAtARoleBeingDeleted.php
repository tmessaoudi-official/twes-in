<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Application\Invitation\InviteRequest;
use App\Tenancy\Application\Invitation\InviteToCompany;
use App\Tenancy\Application\Role\ManageRoles;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/** Racer 0, the owner `owner`, invites `email` at the role `role`, named `named`; racer 1 deletes that role. */
final class InviteAtARoleBeingDeleted implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $company = RacerContext::company($container, $arguments);
        $text = static fn (string $key): string => Rows::text($arguments[$key] ?? null);
        $owner = Uuid::fromString($text('owner'));

        return Signal::overlapping(
            $container, $index, Rows::int($arguments['signal'] ?? null),
            static fn (): string => $container->get(InviteToCompany::class)->handle(new InviteRequest($company->getId(), $text('email'), $text('named')), $owner)->roleName,
            static function () use ($container, $company, $text, $owner): string {
                $container->get(ManageRoles::class)->delete($company, Uuid::fromString($text('role')), $owner, 1);

                return 'deleted';
            },
        );
    }
}
