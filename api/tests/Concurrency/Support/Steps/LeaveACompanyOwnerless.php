<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Identity\Application\Account\FinalizeAccountDeletions;
use App\Shared\Application\Transactions;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Application\Member\ChangeMemberRole;
use App\Tenancy\Domain\Model\Role;
use App\Tests\Concurrency\Support\RaceStep;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * Racer 0 makes the owner `staying` of `company` an administrator and stays a moment before it commits; racer 1 runs the
 * night's deletions, among them the account of the company's other owner.
 */
final class LeaveACompanyOwnerless implements RaceStep
{
    private const int LINGER_US = 700_000;
    private const int BEHIND_US = 250_000;

    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        if (1 === $index) {
            usleep(self::BEHIND_US);

            return $container->get(FinalizeAccountDeletions::class)->handle();
        }
        $staying = Uuid::fromString(Rows::text($arguments['staying'] ?? null));
        $container->get(Transactions::class)->run(static function () use ($container, $arguments, $staying): void {
            $container->get(ChangeMemberRole::class)->handle(Uuid::fromString(Rows::text($arguments['company'] ?? null)), $staying, Role::ADMIN, $staying);
            usleep(self::LINGER_US);
        });

        return null;
    }
}
