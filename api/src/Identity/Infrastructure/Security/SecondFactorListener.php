<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Application\Mfa\SecondFactors;
use App\Identity\Domain\Repository\UserRepository;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\PasswordUpgradeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Stops a login that has passed the password but still owes a second factor.
 *
 * Priority is below `CheckCredentialsListener` (0) and `AccountStateAfterPassword` (-50), so this runs only
 * once the password is known to be right — refusing earlier would turn the endpoint into an oracle for which
 * accounts have MFA. Throwing here means no token is ever created, which is what makes every other endpoint
 * refuse without knowing MFA exists. Symfony strengthens an old password hash on a login that succeeds, which this one
 * never does and the second step does without the password: so it is done here.
 */
#[AsEventListener(priority: -100)]
final readonly class SecondFactorListener
{
    public function __construct(
        private UserRepository $users,
        private PendingSecondFactor $pending,
        private SecondFactors $secondFactors,
        private UserPasswordHasherInterface $hasher,
        private UserProvider $accounts,
    ) {
    }

    public function __invoke(CheckPassportEvent $event): void
    {
        $account = $event->getPassport()->getUser();

        if (!$account instanceof SecurityUser) {
            return;
        }

        $user = $this->users->ofId($account->getId());

        if (null === $user || !$this->secondFactors->has($user)) {
            return;
        }

        $this->strengthenHash($event->getPassport(), $account);
        $this->pending->open($user->getId());

        throw new SecondFactorRequired();
    }

    /** What `PasswordMigratingListener` does, with the password just proved and through the same upgrader. */
    private function strengthenHash(Passport $passport, SecurityUser $account): void
    {
        $badge = $passport->getBadge(PasswordUpgradeBadge::class);
        if (!$badge instanceof PasswordUpgradeBadge || !$this->hasher->needsRehash($account)) {
            return;
        }

        $this->accounts->upgradePassword($account, $this->hasher->hashPassword($account, $badge->getAndErasePlaintextPassword()));
    }
}
