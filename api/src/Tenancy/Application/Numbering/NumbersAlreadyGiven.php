<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Numbering;

use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\NumberingSeries;
use App\Tenancy\Domain\ValueObject\NumberFormat;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The numbers a series would go through that documents already carry, whichever series gave them and whatever its format
 * is now. Comparing the formats in force says nothing of them: asked wherever a series takes a format, a code or its
 * place back, so the refusal comes there and not at the issue the number would collide on.
 */
final readonly class NumbersAlreadyGiven
{
    /** @param iterable<NumbersGiven> $given */
    public function __construct(
        #[AutowireIterator('app.numbering.given')] private iterable $given,
        private ClockInterface $clock,
    ) {
    }

    /** The day the company numbers on, in its own time zone. */
    public function today(Company $company): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone($company->getTimezone()));
    }

    /**
     * The number a series counting on from `$next` would give, and the last one documents carry at or past it; null when
     * it meets none.
     *
     * @return array{next: string, last: string}|null
     */
    public function metFrom(int $next, Company $company, string $documentType, NumberFormat $format, string $establishmentCode): ?array
    {
        $last = null;
        $met = null;
        foreach ($format->daysPrintedAgain($this->today($company)) as $day) {
            foreach ($this->given as $numbers) {
                if (!\in_array($documentType, $numbers->documentTypes(), true)) {
                    continue;
                }
                $highest = $numbers->highest($company->getId(), $documentType, $format->printedOn($day, $establishmentCode));
                // The furthest of them, so a series set past it meets none of the others.
                if (null !== $highest && $highest >= $next && (null === $last || $highest > $last)) {
                    $last = $highest;
                    $met = ['next' => $format->render($next, $day, $establishmentCode), 'last' => $format->render($highest, $day, $establishmentCode)];
                }
            }
        }

        return $met;
    }

    /**
     * What the series, as it stands, would go through; null when it meets none.
     *
     * @return array{next: string, last: string}|null
     */
    public function metBySeries(NumberingSeries $series): ?array
    {
        $company = $series->getCompany();

        return $this->metFrom($series->nextOn($this->today($company)), $company, $series->getDocumentType(), new NumberFormat($series->getFormat()), $series->getEstablishment()->getCode());
    }
}
