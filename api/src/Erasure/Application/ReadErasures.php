<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Erasure\Application;

use App\Erasure\Domain\Model\DataErasure;
use App\Erasure\Domain\Repository\DataErasureRepository;
use App\Identity\Application\StepUp\StepUpRequired;
use App\Tenancy\Domain\Model\Company;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/** What the page counts under each part before anything goes, and the erasure the banner offers to undo. */
final readonly class ReadErasures
{
    public function __construct(
        private ErasureGate $gate,
        private ErasureCatalogue $catalogue,
        private ErasureStore $store,
        private DataErasureRepository $erasures,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Counted now, without touching anything: each part as it would go alone, or, for the parts asked, all of them as they
     * would go together, a customer only a draft names being erased with the drafts and switched off without them.
     *
     * @param mixed $parts null for the page's list
     *
     * @return list<array{part: string, counts: array<string, int>}>
     *
     * @throws OwnerOnly
     * @throws StepUpRequired
     * @throws NoPartChosen
     * @throws UnknownErasurePart
     */
    public function preview(Company $company, Uuid $actorUserId, mixed $parts = null): array
    {
        $this->gate->provedOwner($company, $actorUserId);
        $counted = [];
        foreach (null === $parts ? array_chunk(ErasureCatalogue::PARTS, 1) : [$this->catalogue->chosen($parts)] as $together) {
            $counts = $this->store->count($company->getId(), $this->catalogue->stepsOf($together), $this->catalogue->references());
            foreach ($this->catalogue->actsOf($together) as $act) {
                $counts[$act->part()][$act->counted()] = $act->count($company);
            }
            $counted += $this->catalogue->shaped($counts, $together);
        }

        return \array_map(static fn (string $part, array $counts): array => ['part' => $part, 'counts' => $counts], array_keys($counted), array_values($counted));
    }

    /**
     * The company's erasure that may still be undone, the banner's.
     *
     * @throws OwnerOnly
     */
    public function pending(Company $company, Uuid $actorUserId): ?DataErasure
    {
        $this->gate->owner($company, $actorUserId);
        $erasure = $this->erasures->pendingOf($company->getId());

        return null !== $erasure && $erasure->isUndoableAt($this->clock->now()) ? $erasure : null;
    }
}
