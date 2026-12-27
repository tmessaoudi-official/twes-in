<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Concurrency\Support\Steps;

use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Application\Invitation\AcceptInvitation;
use App\Tenancy\Application\Invitation\AcceptRequest;
use App\Tenancy\Application\Invitation\InviteRequest;
use App\Tenancy\Application\Invitation\InviteToCompany;
use App\Tenancy\Application\Invitation\WithdrawInvitation;
use App\Tenancy\Domain\Model\Role;
use App\Tests\Concurrency\Support\RacerContext;
use App\Tests\Concurrency\Support\RaceStep;
use App\Tests\Concurrency\Support\Signal;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

/**
 * One open invitation, or two of one company, met by two people at once, each by their own act of `acts`: `accept`, by
 * whoever holds the link `tokens[i]`, who makes an account; `withdraw` or `replace`, by the company's owner `owner`, who takes it back or invites
 * the same address again as a plain member; `first`, by the operator `owner`, who invites that address as the company's first owner.
 */
final class AnswerAnInvitation implements RaceStep
{
    public function run(TestContainer $container, int $index, array $arguments): mixed
    {
        $text = static fn (string $key): string => Rows::text($arguments[$key] ?? null);
        [$company, $owner] = [Uuid::fromString($text('company')), Uuid::fromString($text('owner'))];
        $act = static fn (): ?string => match (RacerContext::mine($arguments, 'acts', $index)) {
            'accept' => $container->get(AcceptInvitation::class)->handle(new AcceptRequest(RacerContext::mine($arguments, 'tokens', $index), 'Sonia', $text('password')))->roleName,
            'withdraw' => self::withdrawn($container, $company, Uuid::fromString($text('invitation')), $owner),
            'replace' => $container->get(InviteToCompany::class)->handle(new InviteRequest($company, $text('email'), Role::MEMBER), $owner)->roleName,
            'first' => $container->get(InviteToCompany::class)->handleForPlatform(new InviteRequest($company, $text('email'), Role::OWNER), $owner)->roleName,
            default => throw new \LogicException('The race names no act on the invitation.'),
        };

        return Signal::overlapping($container, $index, Rows::int($arguments['signal'] ?? null), $act, $act);
    }

    private static function withdrawn(TestContainer $container, Uuid $company, Uuid $invitation, Uuid $owner): null
    {
        $container->get(WithdrawInvitation::class)->handle($company, $invitation, $owner);

        return null;
    }
}
