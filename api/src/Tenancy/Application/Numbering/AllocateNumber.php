<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Numbering;

use App\Shared\Application\Transactions;
use App\Tenancy\Application\Closing\OpenBooks;
use App\Tenancy\Domain\Exception\InvalidNumbering;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Repository\NumberingSeriesRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Takes the next number an establishment gives a document type, on the company's own day, from its default series
 * (docs/SPEC.md § 3 Money: numbering is gapless and assigned at issue). It runs inside the transaction that stores
 * the numbered document: the series stays locked until that transaction ends, so two documents never take one number,
 * and a document that fails to be stored gives its number back with the rollback.
 */
final readonly class AllocateNumber
{
    public function __construct(
        private NumberingSeriesRepository $series,
        private Transactions $transactions,
        private ClockInterface $clock,
        private OpenBooks $books,
    ) {
    }

    /**
     * @throws NoNumberingSeries when the establishment numbers no such document
     * @throws InvalidNumbering  when the company's day comes before the month of the series' last number
     */
    public function allocate(Company $company, Establishment $establishment, string $documentType): AllocatedNumber
    {
        if (!$this->transactions->active()) {
            throw new \LogicException('A number is taken inside the transaction that stores its document.');
        }
        if (!$establishment->getCompany()->getId()->equals($company->getId())) {
            throw new \LogicException('An establishment numbers the documents of its own company.');
        }
        $series = $this->series->lockedDefaultFor($establishment->getId(), $documentType)
            ?? throw new NoNumberingSeries(\sprintf('The establishment %s numbers no %s.', $establishment->getCode(), $documentType), $establishment->getCode(), $documentType);

        $now = $this->clock->now();
        $day = $now->setTimezone(new \DateTimeZone($company->getTimezone()));
        // Every numbered document takes its day here, so this one refusal keeps each of them out of a closed period.
        $this->books->admit($company, $day);
        $number = $series->allocate($day, $now);
        $this->series->save($series);

        return new AllocatedNumber($number, new \DateTimeImmutable($day->format('Y-m-d'), new \DateTimeZone('UTC')));
    }

    /**
     * Holds an establishment's series of a document type until the transaction ends, without taking a number: what is
     * written after the series' documents in order, such as their chain, then waits for a number being given as issuing
     * does. Nothing is held where no series numbers that document, since nothing can be numbered there either.
     */
    public function hold(Uuid $establishmentId, string $documentType): void
    {
        if (!$this->transactions->active()) {
            throw new \LogicException('A series is held inside a transaction.');
        }
        $this->series->lockedDefaultFor($establishmentId, $documentType);
    }
}
