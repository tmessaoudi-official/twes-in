<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Records;

use App\Records\Application\RemovalConflict;
use App\Records\Application\RemovalRestored;
use App\Records\Domain\Model\RecordRemoval;
use App\Records\Domain\ValueObject\RemovalKind;
use App\Tenancy\Application\Numbering\ManageNumberingSeries;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * An establishment put back from the bin brings its series back, held to what a format is held to when it is written:
 * another series given the same numbers since, or documents carrying them, refuses the whole restore, rather than the
 * issue they would collide on.
 */
final readonly class RestoredEstablishments implements RemovalRestored
{
    private const string SUBJECT = 'establishment';
    private const string SERIES = 'numbering_series';
    /** Documents already carry the numbers its series would give, `next` to `last`. */
    public const string NUMBERS_GIVEN = 'restore_numbers_given';

    public function __construct(private ManageNumberingSeries $series)
    {
    }

    public function restored(Company $company, RecordRemoval $removal, ?Uuid $actorUserId): void
    {
        if (RemovalKind::Delete !== $removal->getKind() || self::SUBJECT !== $removal->getSubject()) {
            return;
        }
        $met = $this->series->numbersMet($company, $removal->recordIds());
        if (null !== $met) {
            throw new RemovalConflict(self::SERIES, answer: self::NUMBERS_GIVEN, params: $met);
        }
        if ($this->series->shareNumbers($company, $removal->recordIds())) {
            throw new RemovalConflict(self::SERIES);
        }
    }
}
