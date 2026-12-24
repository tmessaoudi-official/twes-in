<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Scanning\Domain\Repository;

use App\Module\Scanning\Domain\Model\ScanPhoto;
use Symfony\Component\Uid\Uuid;

interface ScanPhotoRepository
{
    /**
     * Keeps the photo unless its pairing already holds that many nobody took, sent since `$since`; whether it was
     * kept. Counting and keeping are one step for the pairing: two photos sent at once cannot both count under it.
     */
    public function saveWhileFewerThan(ScanPhoto $photo, int $held, \DateTimeImmutable $since): bool;

    public function ofPairing(Uuid $pairingId, Uuid $photoId): ?ScanPhoto;

    /** Notes the photo taken, or lets it go when it was already: it is handed over once, then once more. */
    public function taken(ScanPhoto $photo, \DateTimeImmutable $now): void;

    /** Clears every photo the phone sent before that moment; how many were cleared. */
    public function removeSentBefore(\DateTimeImmutable $moment): int;
}
