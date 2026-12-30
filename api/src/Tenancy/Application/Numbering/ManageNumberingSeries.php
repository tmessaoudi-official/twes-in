<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Numbering;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Shared\Application\RecordChanged;
use App\Shared\Application\RecordVersions;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Exception\InvalidNumbering;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\NumberingSeries;
use App\Tenancy\Domain\Repository\NumberingSeriesRepository;
use App\Tenancy\Domain\ValueObject\NumberFormat;
use App\Tenancy\Domain\ValueObject\ResetPeriod;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/** A company's numbering series: listed with the number each would issue next, and revised, each change audited. */
final readonly class ManageNumberingSeries implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'numbering_series';
    public const string REVISED = 'numbering_series.revised';

    public function __construct(
        private NumberingSeriesRepository $series,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private Transactions $transactions,
        private RecordVersions $versions,
        private NumbersAlreadyGiven $given,
    ) {
    }

    /** @return list<NumberingSeries> by establishment code, then document type */
    public function list(Company $company): array
    {
        return $this->series->ofCompany($company->getId());
    }

    /** The day a preview numbers for. */
    public function today(): \DateTimeImmutable
    {
        return $this->clock->now();
    }

    /**
     * @throws NumberingSeriesNotFound for a series that does not exist or belongs to another company
     * @throws InvalidNumbering
     * @throws NumberingSeriesOverlap  for a format that could print a number another series of the document prints
     * @throws RecordChanged
     */
    public function revise(Company $company, Uuid $seriesId, NumberingChanges $changes, ?Uuid $actorUserId, ?int $version = null): NumberingSeries
    {
        return $this->transactions->run(function () use ($company, $seriesId, $changes, $actorUserId, $version): NumberingSeries {
            // All of them held: another series given the same format at the same moment is seen here, or waits and sees this one.
            $held = $this->series->lockedOfCompany($company->getId());
            $series = array_find($held, static fn (NumberingSeries $one): bool => $one->getId()->equals($seriesId)) ?? throw new NumberingSeriesNotFound('No such numbering series.');
            if (null !== $version) {
                $this->versions->expect($series, $version);
            }
            $reset = ResetPeriod::tryFrom($changes->resetPeriod)
                ?? throw new InvalidNumbering('resetPeriod', \sprintf('"%s" is not a reset period: %s.', $changes->resetPeriod, implode(', ', array_map(static fn (ResetPeriod $p): string => $p->value, ResetPeriod::cases()))), 'unknown_choice');

            $format = new NumberFormat($changes->format);
            // One document type's numbers are one company's, whichever establishment issues them: the refusal comes
            // here, where the format is written, and not at the issue its number would collide on.
            foreach ($held as $other) {
                if ($other->getDocumentType() !== $series->getDocumentType() || $other->getId()->equals($series->getId())) {
                    continue;
                }
                $code = $other->getEstablishment()->getCode();
                if ($format->mayPrintAsOf(new NumberFormat($other->getFormat()), $series->getEstablishment()->getCode(), $code)) {
                    throw new NumberingSeriesOverlap($code, $other->getFormat(), \sprintf('Numbers of this format could be those of the %s series of establishment %s (%s): give one of them {EST}, or text the other never prints.', $other->getDocumentType(), $code, $other->getFormat()));
                }
            }
            $this->assertGoesThroughNoneItGave($series, $format, $reset, $changes->nextNumber);
            if ($series->revise($format, $reset, $changes->nextNumber, $this->clock->now())) {
                $this->series->save($series);
                $this->audit->record(new AuditEntry(self::ENTITY_TYPE, $series->getId(), self::REVISED, $actorUserId, ['format' => $series->getFormat(), 'next_number' => $series->getNextNumber(), 'reset_period' => $series->getResetPeriod()->value], $company->getId()));
            }

            return $series;
        });
    }

    /**
     * The numbers documents already carry that a series of these establishments would go through, given by one that has
     * another format since; null when they meet none. The company's series held, as a revision holds them.
     *
     * @param list<Uuid> $establishmentIds
     *
     * @return array{next: string, last: string}|null
     */
    public function numbersMet(Company $company, array $establishmentIds): ?array
    {
        foreach ($this->series->lockedOfCompany($company->getId()) as $one) {
            $met = array_any($establishmentIds, static fn (Uuid $id): bool => $id->equals($one->getEstablishment()->getId())) ? $this->given->metBySeries($one) : null;
            if (null !== $met) {
                return $met;
            }
        }

        return null;
    }

    /**
     * Whether a series of these establishments could print a number another of the company's prints. All of them held, as
     * a revision holds them.
     *
     * @param list<Uuid> $establishmentIds
     */
    public function shareNumbers(Company $company, array $establishmentIds): bool
    {
        $held = $this->series->lockedOfCompany($company->getId());

        return array_any($held, static fn (NumberingSeries $one): bool => array_any($establishmentIds, static fn (Uuid $id): bool => $id->equals($one->getEstablishment()->getId()))
            && array_any($held, static fn (NumberingSeries $other): bool => $other->getDocumentType() === $one->getDocumentType() && !$other->getId()->equals($one->getId())
                && new NumberFormat($one->getFormat())->mayPrintAsOf(new NumberFormat($other->getFormat()), $one->getEstablishment()->getCode(), $other->getEstablishment()->getCode())));
    }

    /**
     * Its own numbers too: a series put back to a format it had before, its sequence started again meanwhile, would
     * resume below the last number given in it, and every document it reaches there would be refused as taken.
     *
     * @throws InvalidNumbering
     */
    private function assertGoesThroughNoneItGave(NumberingSeries $series, NumberFormat $format, ResetPeriod $reset, int $nextNumber): void
    {
        if ($format->pattern === $series->getFormat() && $reset === $series->getResetPeriod() && ($series->isNumbered() || $nextNumber === $series->getNextNumber())) {
            return;
        }
        $day = $this->given->today($series->getCompany());
        $met = $this->given->metFrom($series->isNumbered() ? $series->nextOn($day, $reset) : $nextNumber, $series->getCompany(), $series->getDocumentType(), $format, $series->getEstablishment()->getCode());
        if (null !== $met) {
            throw new InvalidNumbering('format', \sprintf('The series would resume at %s in this format, and documents already carry its numbers up to %s: write it another text.', $met['next'], $met['last']), 'format_numbers_given', $met);
        }
    }

    public function auditActions(): array
    {
        return [
            self::REVISED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
