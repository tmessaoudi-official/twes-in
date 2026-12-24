<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Erasure\Application;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Erasure\Domain\Repository\DataErasureRepository;
use App\Files\Application\DeleteLeftBytes;
use App\Files\Application\Files;
use App\Shared\Application\Pass\PassFailures;
use App\Shared\Application\Transactions;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Ends every erasure whose window is over: it becomes final, its copy is deleted, and so are the files only the copy
 * still named. Running it again ends nothing twice, and one that fails keeps none of the others waiting. The files' bytes go once their records are gone for good, after the
 * commit: bytes left behind by a crash in between are only unused, never served.
 */
final readonly class EndDueErasures implements DeclaresAuditActions
{
    public const string ENDED = 'data.erasure_final';

    public function __construct(
        private DataErasureRepository $erasures,
        private ErasureStore $store,
        private ErasureCatalogue $catalogue,
        private Files $files,
        private DeleteLeftBytes $bytes,
        private PassFailures $failures,
        private AuditTrail $audit,
        private Transactions $transactions,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param ?Uuid $companyId that company's alone, for a person asking: its failure is then theirs to be told
     *
     * @return int how many erasures it ended
     */
    public function handle(?Uuid $companyId = null): int
    {
        $now = $this->clock->now();
        $ended = 0;
        foreach ($this->erasures->dueAt($now, $companyId) as $id) {
            try {
                $keys = $this->end($id, $now);
            } catch (\Throwable $failure) {
                if (null !== $companyId) {
                    throw $failure;
                }
                $this->failures->letGo($failure, 'The erasure {erasure} could not be ended: {reason}', ['erasure' => $id->toRfc4122()]);

                continue;
            }
            if (null !== $keys) {
                $this->bytes->under($keys);
                ++$ended;
            }
        }

        return $ended;
    }

    /** @return list<string>|null where the bytes of the files it let go are; null when it is not due any more */
    private function end(Uuid $id, \DateTimeImmutable $now): ?array
    {
        return $this->transactions->run(function () use ($id, $now): ?array {
            $erasure = $this->erasures->lockedOfId($id);
            if (null === $erasure || !$erasure->finishIfDue($now)) {
                return null;
            }
            $company = $erasure->getCompany()->getId();
            $named = $this->store->forget($company, $id, $this->catalogue->files());
            $this->erasures->save($erasure);
            // Nobody ends it: its time does, so the journal names no one.
            $this->audit->record(new AuditEntry(EraseData::ENTITY_TYPE, $id, self::ENDED, null, ['parts' => $erasure->getParts(), 'counts' => $erasure->getCounts()], $company));

            return $this->files->forget($company, $named);
        });
    }

    public function auditActions(): array
    {
        return [
            self::ENDED => new Recorded(EraseData::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
