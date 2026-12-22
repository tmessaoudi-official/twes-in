<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Application\Mfa\Totp;

use App\Identity\Application\Mfa\SecondFactorAlreadyEnrolled;
use App\Identity\Application\SecretCipher;
use App\Identity\Application\StepUp\ConfirmStepUp;
use App\Identity\Application\StepUp\StepUpRequired;
use App\Identity\Application\TotpCodes;
use App\Identity\Domain\Repository\UserRepository;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * Step one of enrolment: a secret is generated and stored pending.
 *
 * It is not a second factor yet. Nothing about the account changes until a real code proves the authenticator
 * read the secret correctly, which is what keeps a mis-scanned QR code from enabling a factor nobody can
 * satisfy. Starting again replaces a pending secret, never one already in force.
 */
final readonly class BeginTotpEnrolment
{
    public function __construct(
        private UserRepository $users,
        private TotpCodes $totp,
        private SecretCipher $cipher,
        private ConfirmStepUp $stepUp,
        #[Autowire(param: 'app.mfa.issuer')]
        private string $issuer,
        private ClockInterface $clock,
        private Transactions $transactions,
    ) {
    }

    /** @throws StepUpRequired when this sign-in has no fresh proof: a taken session must not plant a factor of its own */
    public function handle(Uuid $userId): TotpEnrolment
    {
        $user = $this->users->ofId($userId);

        if (null === $user) {
            throw new \DomainException('No such user.');
        }

        // Refused before a proof is asked: one given for an app that cannot be added would be asked for nothing.
        if ($user->hasTotp()) {
            throw new SecondFactorAlreadyEnrolled();
        }

        if (!$this->stepUp->isRecent($userId)) {
            throw new StepUpRequired();
        }

        $secret = $this->totp->generateSecret();
        $this->transactions->run(function () use ($userId, $secret): void {
            // Again under the row's lock: an app confirmed meanwhile, in another tab, stays the one in force.
            $user = $this->users->lockedOfId($userId) ?? throw new \DomainException('No such user.');
            if ($user->hasTotp()) {
                throw new SecondFactorAlreadyEnrolled();
            }
            $user->beginTotpEnrolment($this->cipher->encrypt($secret), $this->clock->now());
            $this->users->save($user);
        });

        // The plaintext secret leaves here exactly once, to be shown to its owner and never stored in clear.
        return new TotpEnrolment($secret, $this->totp->provisioningUri($secret, $user->getEmail()->value, $this->issuer));
    }
}
