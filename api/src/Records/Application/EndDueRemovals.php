<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Records\Application;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Files\Application\DeleteLeftBytes;
use App\Files\Application\Files;
use App\Records\Domain\Repository\RecordRemovalRepository;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Ends every delete whose window is over: it becomes final, its copy goes, and the files only the copy named go with it.
 * Running it again ends nothing twice, and one that fails keeps none of the others waiting. A restore never waits on it: the removal refuses one past its window by itself.
 */
final readonly class EndDueRemovals implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'record_removal';
    public const string ENDED = 'record_removal.final';

    public function __construct(
        private RecordRemovalRepository $removals,
        private RecordStore $store,
        private Files $files,
        private DeleteLeftBytes $bytes,
        private PassFailures $failures,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
    ) {
    }

    /** @return int how many deletes it ended */
    public function handle(?Uuid $companyId = null): int
    {
        $now = $this->clock->now();
        $ended = 0;
        foreach ($this->removals->due($now, $companyId) as ['company' => $company, 'id' => $id]) {
            try {
                $keys = $this->end($company, $id, $now);
            } catch (\Throwable $failure) {
                $this->failures->letGo($failure, 'The delete {removal} of {company} could not be made final: {reason}', ['removal' => $id->toRfc4122(), 'company' => $company->toRfc4122()]);

                continue;
            }
            if (null !== $keys) {
                // The bytes once their records are gone for good: bytes without a record are only unused.
                $this->bytes->under($keys);
                ++$ended;
            }
        }

        return $ended;
    }

    /** @return list<string>|null where the bytes of the files it let go are; null when it is not due any more */
    private function end(Uuid $company, Uuid $id, \DateTimeImmutable $now): ?array
    {
        return $this->transactions->run(function () use ($company, $id, $now): ?array {
            $removal = $this->removals->lockedOfId($company, $id);
            if (null === $removal || $removal->getEffectiveAt() > $now) {
                return null;
            }
            $removal->end($now);
            $unnamed = $this->store->forget($company, $id);
            $this->removals->save($removal);
            // Also what tells an open « Récemment supprimés » to drop it.
            $this->audit->record(new AuditEntry(self::ENTITY_TYPE, $id, self::ENDED, null, ['subject' => $removal->getSubject(), 'records' => \count($removal->getItems())], $company));

            return $this->files->forget($company, $unnamed);
        });
    }

    public function auditActions(): array
    {
        return [
            self::ENDED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
