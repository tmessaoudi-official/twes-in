<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Identity\Application\Security\SecurityChange;
use App\Identity\Application\Security\SecurityNotices;
use App\Identity\Domain\ValueObject\Email;
use Symfony\Component\Uid\Uuid;

/** Keeps the notices a use case asked for, for a unit test to read. */
final class RecordedSecurityNotices implements SecurityNotices
{
    /** @var list<SecurityChange> */
    public array $told = [];

    /** @var list<Uuid> the account each notice was for, in the same order */
    public array $userIds = [];

    /** @var list<string|null> the address each was sent to when it is not the account's own, in the same order */
    public array $to = [];

    /** @var list<\DateTimeImmutable> the end of each lock told of */
    public array $until = [];

    public function tell(Uuid $userId, SecurityChange $change, ?string $passkeyName = null, ?\DateTimeImmutable $until = null, ?Email $to = null): void
    {
        $this->told[] = $change;
        $this->userIds[] = $userId;
        $this->to[] = $to?->value;
        if (null !== $until) {
            $this->until[] = $until;
        }
    }
}
