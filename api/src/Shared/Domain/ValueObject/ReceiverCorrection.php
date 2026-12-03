<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Shared\Domain\ValueObject;

use Symfony\Component\Uid\Uuid;

/**
 * A receiver put right, kept on the document beside the one it names now: who it named before (null for nobody), the
 * contact or member they were, when it was put right and by whose account. The journal says only that the field
 * changed, never a person's name, so without this the name a correction replaced would be gone, and a correction made
 * by mistake or on purpose could not be told from the truth.
 */
final readonly class ReceiverCorrection
{
    /**
     * The entry a document appends to its corrections as it names someone else.
     *
     * @return array{previous: string|null, previousContactId: string|null, correctedAt: string, correctedBy: string|null}
     */
    public static function entry(?Receiver $previous, \DateTimeImmutable $at, ?Uuid $by): array
    {
        return [
            'previous' => $previous?->name,
            'previousContactId' => $previous?->contactId?->toRfc4122(),
            'correctedAt' => $at->format(\DATE_ATOM),
            'correctedBy' => $by?->toRfc4122(),
        ];
    }
}
