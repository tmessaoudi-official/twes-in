<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Reports\Infrastructure\ApiPlatform\Payload;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ParameterNotFound;
use App\Module\Reports\Application\DeclaresReport;
use App\Module\Reports\Application\InvalidReportRequest;
use App\Module\Reports\Application\ReportComparison;
use App\Module\Reports\Application\ReportContext;
use App\Module\Reports\Application\ReportOption;
use App\Module\Reports\Application\ReportPeriod;
use App\Shared\Domain\Service\WrittenDay;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Shared\Infrastructure\ApiPlatform\Payload\Paging;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * What a report's address asks: the period's two days, the comparison and the establishment, once API Platform checked
 * their shapes, and the choices among the options a report offers, which only the report can check.
 */
final readonly class ReportRequest
{
    private function __construct(
        private ?string $from,
        private ?string $to,
        public ReportComparison $comparison,
        public ?Uuid $establishment,
        /** @var array<array-key, mixed> the whole query string, where each report's options are read */
        private array $query = [],
    ) {
    }

    /** @param array<string, mixed> $context the provider's context, whose request carries the options' names */
    public static function of(Operation $operation, array $context = []): self
    {
        $request = $context['request'] ?? null;

        return self::read(self::given($operation, 'from'), self::given($operation, 'to'), self::given($operation, 'compare'), self::given($operation, 'establishment'), $request instanceof Request ? $request->query->all() : []);
    }

    /** What the address gave for a parameter, null when it gave nothing. */
    private static function given(Operation $operation, string $key): mixed
    {
        $value = Paging::value($operation, $key);

        return $value instanceof ParameterNotFound ? null : $value;
    }

    /**
     * The same four values from a query string, for the report's file, which a plain controller serves: the screen hands
     * over the address it is already showing.
     *
     * @param array<array-key, mixed> $query
     */
    public static function ofQuery(array $query): self
    {
        return self::read($query['from'] ?? null, $query['to'] ?? null, $query['compare'] ?? null, $query['establishment'] ?? null, $query);
    }

    /** @param array<array-key, mixed> $query */
    private static function read(mixed $from, mixed $to, mixed $compare, mixed $establishment, array $query): self
    {
        if (null !== $compare && (!\is_string($compare) || null === ReportComparison::tryFrom($compare))) {
            $choices = implode(', ', \array_map(static fn (ReportComparison $each): string => $each->value, ReportComparison::cases()));

            throw DomainRule::refused('compare', \sprintf('One of %s.', $choices), 'not_one_of', ['choices' => $choices]);
        }
        // Read as no establishment, a malformed one would hand over the whole company's figures under a narrower address.
        if (null !== $establishment && (!\is_string($establishment) || !Uuid::isValid($establishment))) {
            throw DomainRule::refused('establishment', 'The identifier of one of the company\'s establishments.', 'invalid_value');
        }

        return new self(
            self::day($from, 'from'),
            self::day($to, 'to'),
            null === $compare ? ReportComparison::None : ReportComparison::from($compare),
            null === $establishment ? null : Uuid::fromString($establishment),
            $query,
        );
    }

    /**
     * The context the report reads under the choices asked among the options it offers. An option some report offers,
     * named for one that offers none, is refused as a period is for a report of today, rather than read as nothing; a
     * name no report offers is no option and is left alone.
     *
     * @param list<string> $known the names of every option some report offers
     */
    public function withOptions(DeclaresReport $report, ReportContext $context, array $known): ReportContext
    {
        $offered = [];
        foreach ($report->options() as $option) {
            $offered[$option->name] = $option;
        }
        $chosen = [];
        foreach ($known as $name) {
            if (!\array_key_exists($name, $this->query)) {
                continue;
            }
            $option = $offered[$name] ?? throw DomainRule::refused($name, \sprintf('The report %s takes no option %s.', $report->key(), $name), 'invalid_value');
            $chosen[$name] = self::choice($option, $this->query[$name]);
        }

        return new ReportContext($context->company, $context->today, $context->may, $context->establishmentId, $chosen);
    }

    private static function choice(ReportOption $option, mixed $value): string
    {
        if (!\is_string($value) || !\in_array($value, $option->choices, true)) {
            $choices = implode(', ', $option->choices);

            throw DomainRule::refused($option->name, \sprintf('One of %s.', $choices), 'not_one_of', ['choices' => $choices]);
        }

        return $value;
    }

    /**
     * The days the report reads: the two asked, which a report of a period requires, or today alone for a report of today,
     * which takes none, so that a period sent to it is refused rather than silently read as today. A period reads the
     * operator's most days at once (`$longestDays`, both ends included), said with that number.
     */
    public function periodFor(DeclaresReport $report, ReportContext $context, int $longestDays): ReportPeriod
    {
        if (!$report->periodic()) {
            if (null !== $this->from || null !== $this->to) {
                throw DomainRule::refused('from', \sprintf('The report %s reads today and takes no period.', $report->key()), 'invalid_value');
            }

            return new ReportPeriod($context->today, $context->today);
        }
        if (null === $this->from || null === $this->to) {
            throw DomainRule::refused(null === $this->from ? 'from' : 'to', \sprintf('The report %s reads a period, from one day to another.', $report->key()), 'value_required');
        }
        try {
            $period = new ReportPeriod(new \DateTimeImmutable($this->from), new \DateTimeImmutable($this->to));
        } catch (InvalidReportRequest $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason, $refused->params, $refused);
        }
        if ($period->from->diff($period->to)->days >= $longestDays) {
            throw DomainRule::refused('to', \sprintf('A report reads at most %d days.', $longestDays), 'period_longest', ['days' => $longestDays]);
        }

        return $period;
    }

    /**
     * A day the calendar has, or null when the address names none: `createFromFormat` rolls 2026-13-45 into the next
     * year rather than failing, so the day read back must be the day written.
     */
    private static function day(mixed $value, string $key): ?string
    {
        if (null === $value) {
            return null;
        }
        if (!\is_string($value) || null === WrittenDay::parsed($value)) {
            throw DomainRule::refused($key, 'A calendar day, YYYY-MM-DD.', 'not_a_date');
        }

        return $value;
    }
}
