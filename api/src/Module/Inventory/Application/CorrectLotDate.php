<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Application;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Module\Inventory\Domain\Model\StockLot;
use App\Module\Inventory\Domain\Repository\StockLotRepository;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Puts right the date a lot is used by, typed wrong as its goods came in. Too late, expired goods would leave with no
 * word; too early, the only way out was a release, which records that a person let expired goods go. The order goods
 * leave in and « À surveiller » read the lot's own date, so both follow at once; what left before keeps its movements.
 * The journal names the lot and, where a release was taken back with the mistake it was made on, who had released it.
 */
final readonly class CorrectLotDate implements DeclaresAuditActions
{
    public const string KIND = 'stock';
    public const string CORRECTED = 'stock.lot_date_corrected';

    public function __construct(
        private StockLotRepository $lots,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private Transactions $transactions,
    ) {
    }

    /** @throws StockLotNotFound */
    public function correct(Company $company, Uuid $lotId, ?\DateTimeImmutable $expiresOn, Uuid $actorUserId): StockLot
    {
        return $this->transactions->run(function () use ($company, $lotId, $expiresOn, $actorUserId): StockLot {
            // Held by its code first, as a receipt, a count and a merge hold it: they give a date to a lot that has none.
            $named = $this->lots->ofIdInCompany($lotId, $company->getId()) ?? throw new StockLotNotFound();
            $this->lots->lock($named->getProduct()->getId(), $named->getCode());
            $lot = $this->lots->heldOfIdInCompany($lotId, $company->getId()) ?? throw new StockLotNotFound();
            $releasedBy = $lot->getReleasedBy();
            if (!$lot->correctDate($expiresOn, $this->clock->now()->setTimezone(new \DateTimeZone($company->getTimezone())))) {
                return $lot;
            }
            $this->lots->save($lot);
            $this->audit->record(new AuditEntry(
                self::KIND,
                $lot->getProduct()->getId(),
                self::CORRECTED,
                $actorUserId,
                [
                    'fields' => ['expiresOn'],
                    'lotId' => $lot->getId()->toRfc4122(),
                    ...(null !== $releasedBy && null === $lot->getReleasedAt() ? ['releasedBy' => $releasedBy->toRfc4122()] : []),
                ],
                companyId: $company->getId(),
            ));

            return $lot;
        });
    }

    public function auditActions(): array
    {
        return [self::CORRECTED => new Recorded(self::KIND, AuditScope::Company)];
    }
}
