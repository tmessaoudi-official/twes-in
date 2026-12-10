<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Identity\Infrastructure\StepUp;

use App\Identity\Application\StepUp\StepUpProofs;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The proof of who is at the screen, for work the worker does for a person who sent it from a screen (an import). The
 * worker has no sign-in: the request judged the proof when the work was sent, exactly as it judges it for itself, and
 * the work carries that judgment. While it runs, a proof the request found is answered as given now, so the work asks
 * for what it asks for whatever the queue's wait, and one it did not find as none. Outside such work it is the
 * sign-in's own, unchanged.
 */
#[AsDecorator(SessionStepUpProofs::class)]
final class ProofsCarried implements StepUpProofs, ResetInterface
{
    /** What the request judged, while carried work runs; null outside it. */
    private ?bool $carried = null;

    public function __construct(
        #[AutowireDecorated] private readonly StepUpProofs $inner,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Runs work sent from a screen with the judgment its request made.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function carrying(bool $proved, callable $work): mixed
    {
        if (null !== $this->carried) {
            throw new \LogicException('Work carrying a proof never nests.');
        }
        $this->carried = $proved;
        try {
            return $work();
        } finally {
            $this->carried = null;
        }
    }

    public function remember(Uuid $userId, \DateTimeImmutable $at, bool $withSecondFactor): void
    {
        $this->outsideCarriedWork();
        $this->inner->remember($userId, $at, $withSecondFactor);
    }

    public function lastFor(Uuid $userId, bool $withSecondFactor): ?\DateTimeImmutable
    {
        if (null !== $this->carried) {
            // Judged by the request for this account, with the factor it needs: none is asked for here again.
            return $this->carried ? $this->clock->now() : null;
        }

        return $this->inner->lastFor($userId, $withSecondFactor);
    }

    public function failed(Uuid $userId): int
    {
        $this->outsideCarriedWork();

        return $this->inner->failed($userId);
    }

    public function forget(): void
    {
        $this->outsideCarriedWork();
        $this->inner->forget();
    }

    public function reset(): void
    {
        $this->carried = null;
    }

    /** Proving, or failing to, is a person's at a screen: carried work only reads what the request judged. */
    private function outsideCarriedWork(): void
    {
        if (null !== $this->carried) {
            throw new \LogicException('Carried work proves nothing: it reads the proof its request judged.');
        }
    }
}
