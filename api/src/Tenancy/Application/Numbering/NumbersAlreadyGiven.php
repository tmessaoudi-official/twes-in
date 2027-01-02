<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Application\Numbering;

use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\NumberingSeries;
use App\Tenancy\Domain\Repository\NumberingSeriesRepository;
use App\Tenancy\Domain\ValueObject\NumberFormat;
use App\Tenancy\Domain\ValueObject\ResetPeriod;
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
        private NumberingSeriesRepository $series,
        private ClockInterface $clock,
    ) {
    }

    /** The day the company numbers on, in its own time zone. */
    private function today(Company $company): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone($company->getTimezone()));
    }

    /**
     * What a series no document is numbered from yet would go through, begun at `$next`: the number it would give today,
     * and the furthest one documents carry on its way; null when it meets none.
     *
     * @return array{next: string, last: string}|null
     */
    public function metBegunAt(int $next, ResetPeriod $reset, Company $company, string $documentType, NumberFormat $format, string $establishmentCode): ?array
    {
        $period = static fn (\DateTimeImmutable $day): array => [(int) $day->format('Y'), (int) $day->format('n')];
        $today = $period($this->today($company));

        // Begun today, it starts again in a later period, where it may be begun as well: the lower of the two.
        return $this->met(static fn (\DateTimeImmutable $day): int => $reset->startsAgain($today, $period($day)) ? 1 : $next, $company, $documentType, $format, $establishmentCode);
    }

    /**
     * What a series would go through as it stands, or under another format and another way of starting again; null when
     * it meets none.
     *
     * @return array{next: string, last: string}|null
     */
    public function metBySeries(NumberingSeries $series, ?NumberFormat $format = null, ?ResetPeriod $reset = null): ?array
    {
        [$company, $type, $code] = [$series->getCompany(), $series->getDocumentType(), $series->getEstablishment()->getCode()];
        [$format, $reset] = [$format ?? new NumberFormat($series->getFormat()), $reset ?? $series->getResetPeriod()];

        return $series->isNumbered()
            ? $this->met(static fn (\DateTimeImmutable $day): int => $series->nextOn($day, $reset), $company, $type, $format, $code)
            : $this->metBegunAt($series->getNextNumber(), $reset, $company, $type, $format, $code);
    }

    /**
     * @param \Closure(\DateTimeImmutable): int $nextOn
     *
     * @return array{next: string, last: string}|null
     */
    private function met(\Closure $nextOn, Company $company, string $documentType, NumberFormat $format, string $establishmentCode): ?array
    {
        $today = $this->today($company);
        $months = array_filter(\array_map(static fn (NumberingSeries $one): ?\DateTimeImmutable => $one->getDocumentType() === $documentType ? $one->furthestMonth() : null, $this->series->ofCompany($company->getId())));
        $last = null;
        $met = null;
        foreach ($format->daysPrintedAgain($today, [] === $months ? null : max($months)) as $day) {
            foreach ($this->given as $numbers) {
                if (!\in_array($documentType, $numbers->documentTypes(), true)) {
                    continue;
                }
                $highest = $numbers->highest($company->getId(), $documentType, $format->printedOn($day, $establishmentCode));
                // The furthest of them, so a series set past it meets none of the others.
                if (null !== $highest && $highest >= $nextOn($day) && (null === $last || $highest > $last)) {
                    $last = $highest;
                    $met = ['next' => $format->render($nextOn($today), $today, $establishmentCode), 'last' => $format->render($highest, $day, $establishmentCode)];
                }
            }
        }

        return $met;
    }
}
