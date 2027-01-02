<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Reports\Infrastructure\Export;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Fiscal\Application\CurrencyScales;
use App\ImportExport\Application\Export\AskedFile;
use App\ImportExport\Application\Export\DeclaresMadeFile;
use App\ImportExport\Application\Export\ExportQuery;
use App\ImportExport\Application\Export\ExportRefused;
use App\Module\Reports\Application\DeclaresReport;
use App\Module\Reports\Application\InvalidReportRequest;
use App\Module\Reports\Application\ReportCatalogue;
use App\Module\Reports\Application\ReportColumn;
use App\Module\Reports\Application\ReportColumnKind;
use App\Module\Reports\Application\ReportContext;
use App\Module\Reports\Application\ReportExportSettings;
use App\Module\Reports\Application\ReportResult;
use App\Module\Reports\Application\RunReport;
use App\Module\Reports\Infrastructure\ApiPlatform\Payload\ReportContexts;
use App\Module\Reports\Infrastructure\ApiPlatform\Payload\ReportRequest;
use App\Module\Reports\Infrastructure\Http\ReportPeriodBounds;
use App\Settings\Application\ReadSetting;
use App\Shared\Application\Spreadsheet\FileAmounts;
use App\Shared\Application\Spreadsheet\FilePeriod;
use App\Shared\Application\Spreadsheet\SpreadsheetFormat;
use App\Shared\Application\Spreadsheet\SpreadsheetWriter;
use App\Shared\Domain\Service\WrittenDay;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Domain\Model\Company;
use App\Texts\Application\ScreenWords;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Validator\ConstraintViolation;

/**
 * A report as a file, `…/exports/reports.{csv,xlsx}?report=<key>&…`, read under the period, comparison, establishment
 * and options its screen shows, made by the import worker as every file is. Anyone who may read the company asks for
 * it; the report itself then asks its subject's permission, when asked, when made and when fetched, and a report the
 * person may not read is answered as one there is not.
 *
 * The file is the report's own figures, as a spreadsheet reads them: a header of the columns' keys, each with the values
 * that make it say what it counts (`late_1(from=1,to=30)`), the figures of the period compared beside the period's
 * under `<key>.previous` when there is one, and the totals last. A company may ask for the words its screen shows
 * instead (`reports.export_headers`), in the language the person asked in: each column's word, filled in with its
 * values, the period compared said after it in brackets, and the totals line named. A report of today keeps the day it
 * was asked on, so a file made after midnight reads the day the person saw.
 */
final readonly class ReportFile implements DeclaresMadeFile
{
    public const string KEY = 'reports';

    /** The parameter naming the report. */
    public const string REPORT = 'report';

    /** The day a report of today was asked on, kept with the parameters for the worker; never taken from the address. */
    private const string ASKED_ON = 'askedOn';

    /** The report screens' own texts, which word a file's headings when the company asks for words. */
    private const string TEXTS = 'screen:reports';

    public function __construct(
        private ReportContexts $contexts,
        private ReportCatalogue $catalogue,
        private RunReport $run,
        private SpreadsheetWriter $writer,
        private ReadSetting $settings,
        private ScreenWords $words,
        private CurrencyScales $scales,
        #[Autowire(param: ReportPeriodBounds::LONGEST)]
        private int $longestDays,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function permission(): string
    {
        return ReportContexts::PERMISSION;
    }

    public function module(): string
    {
        return ReportCatalogue::MODULE;
    }

    public function formats(): array
    {
        return [SpreadsheetFormat::Csv->value, SpreadsheetFormat::Xlsx->value];
    }

    public function mediaType(string $format): string
    {
        return SpreadsheetFormat::from($format)->mediaType();
    }

    public function readable(Company $company, ExportQuery $query): bool
    {
        return null !== $this->report($company, $query);
    }

    public function asked(Company $company, ExportQuery $query, string $format): AskedFile
    {
        $report = $this->report($company, $query) ?? throw self::none();
        $parameters = $query->parameters();
        unset($parameters[self::ASKED_ON]);
        [$asked, $reading] = $this->reading($company, $report, $parameters, null);
        // What the question asks that the report cannot answer is refused before a proof is asked: one given for it would
        // be asked for nothing. Refused as the screen's address is, on the parameter it names.
        $period = $asked->periodFor($report, $reading, $this->longestDays);
        try {
            $this->run->refuseWhatCannotRun($report, $reading, $asked->comparison);
        } catch (InvalidReportRequest $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason, $refused->params, $refused);
        }
        if (!$report->periodic()) {
            $parameters[self::ASKED_ON] = $reading->today->format('Y-m-d');
        }

        return new AskedFile(new FilePeriod($period->from, $period->to)->fileName($report->key(), SpreadsheetFormat::from($format)), $parameters);
    }

    public function make(Company $company, ExportQuery $query, string $format, string $path, string $language): void
    {
        $report = $this->report($company, $query) ?? throw self::none();
        $askedOn = $query->text(self::ASKED_ON);
        try {
            [$asked, $reading] = $this->reading($company, $report, $query->parameters(), null === $askedOn ? null : WrittenDay::parsed($askedOn));
            $result = $this->run->run($report, $reading, $asked->periodFor($report, $reading, $this->longestDays), $asked->comparison);
        } catch (InvalidReportRequest $refused) {
            throw new ExportRefused($refused->field, $refused->getMessage(), $refused->reason, $refused->params, $refused);
        } catch (ValidationException $refused) {
            throw self::asTheAskSaysIt($refused);
        }

        $this->writer->write($path, SpreadsheetFormat::from($format), self::lines($result, $this->headings($company, $language), new FileAmounts($this->scales->of($company->getCurrency()))), self::textColumns($result));
    }

    public function audited(ExportQuery $query): array
    {
        $parameters = $query->parameters();
        $report = $query->text(self::REPORT) ?? '';
        unset($parameters[self::REPORT], $parameters[self::ASKED_ON]);

        // Recorded as before it was made by the worker: the report by its key, its parameters by name.
        return ['subject' => 'report:'.$report, 'filters' => \array_map(\strval(...), array_keys($parameters))];
    }

    /** The report the file names, or null when there is none this person may read, which the caller answers as absent. */
    private function report(Company $company, ExportQuery $query): ?DeclaresReport
    {
        $key = $query->text(self::REPORT);

        return null === $key ? null : $this->catalogue->declarationOf($key, $this->contexts->in($company, null));
    }

    /**
     * The question as the address asks it and the context the report reads under it.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @return array{ReportRequest, ReportContext}
     */
    private function reading(Company $company, DeclaresReport $report, array $parameters, ?\DateTimeImmutable $today): array
    {
        $asked = ReportRequest::ofQuery($parameters);
        $reading = $this->contexts->in($company, $asked->establishment, $today);

        // The file is the report its screen shows, under the same options, refused as the screen's address would be.
        return [$asked, $asked->withOptions($report, $reading, $this->catalogue->optionNames())];
    }

    /**
     * What the question read when it was asked and no longer does (a period past what the operator lets a report read
     * since), on the parameter, for the reason and with the numbers the ask itself answers with.
     */
    private static function asTheAskSaysIt(ValidationException $refused): ExportRefused
    {
        $violations = $refused->getConstraintViolationList();
        // The address is read one parameter at a time, so a refusal of it holds one violation, made by DomainRule.
        $violation = $violations->has(0) ? $violations->get(0) : null;
        $payload = $violation instanceof ConstraintViolation ? $violation->getConstraint()?->payload : null;
        if (null === $violation || !\is_array($payload) || !\is_string($payload['reason'] ?? null)) {
            throw new \LogicException('A report refuses a question with its reason.', 0, $refused);
        }
        $params = [];
        foreach (\is_array($payload['params'] ?? null) ? $payload['params'] : [] as $name => $value) {
            if (\is_string($name) && (\is_int($value) || \is_string($value))) {
                $params[$name] = $value;
            }
        }

        return new ExportRefused(DomainRule::WHOLE_REQUEST === $violation->getPropertyPath() ? null : $violation->getPropertyPath(), (string) $violation->getMessage(), $payload['reason'], $params, $refused);
    }

    private static function none(): ExportRefused
    {
        return new ExportRefused(self::REPORT, 'There is no report by that name.', 'invalid_value');
    }

    /**
     * How the file names its columns and its totals line: by keys, or by the screen's words.
     *
     * @return array{\Closure(ReportColumn): string, \Closure(ReportColumn): string, string} a column, the same column of the
     *                                                                                       period compared, the totals line
     */
    private function headings(Company $company, string $language): array
    {
        if (!ReportExportSettings::inWords($this->settings, $company)) {
            return [self::heading(...), static fn (ReportColumn $column): string => self::heading($column).'.previous', 'total'];
        }
        $say = $this->words->of($company, $language, self::TEXTS);
        // The screen's own rule: the brackets of a series (late_1, late_2) share one word, their days telling them apart.
        $word = static fn (ReportColumn $column): string => $say('reports.columns.'.preg_replace('/_\d+$/D', '', $column->key), $column->params) ?? self::heading($column);
        $previous = $say('reports.previous') ?? 'previous';

        return [$word, static fn (ReportColumn $column): string => $word($column).' ('.$previous.')', $say('reports.total') ?? 'total'];
    }

    /**
     * @param array{\Closure(ReportColumn): string, \Closure(ReportColumn): string, string} $named
     *
     * @return \Generator<int, list<string>> the header, every row, then the totals
     */
    private static function lines(ReportResult $result, array $named, FileAmounts $amounts): \Generator
    {
        // An amount is written as every file writes one, at the currency's decimals; any other figure as the report counted it.
        $cell = static fn (ReportColumn $column, string|int|null $value): string => ReportColumnKind::Amount === $column->kind && null !== $value ? $amounts->written((string) $value) : self::cell($value);
        [$heading, $previousHeading, $totalLine] = $named;
        $compared = null !== $result->comparison;
        $counted = array_values(array_filter($result->columns, static fn (ReportColumn $column): bool => $column->kind->counts()));

        $header = \array_map($heading, $result->columns);
        if ($compared) {
            array_push($header, ...\array_map($previousHeading, $counted));
        }
        yield $header;

        foreach ($result->rows as ['row' => $row, 'previous' => $previous]) {
            $line = \array_map(static fn (ReportColumn $column): string => $cell($column, $row->cells[$column->key] ?? null), $result->columns);
            if ($compared) {
                array_push($line, ...\array_map(static fn (ReportColumn $column): string => $cell($column, $previous[$column->key] ?? null), $counted));
            }
            yield $line;
        }

        $totals = \array_map(static fn (ReportColumn $column): string => $cell($column, $result->totals[$column->key] ?? null), $result->columns);
        // The first column names the line: it is a label or a day, which no total adds up.
        $totals[0] = $totalLine;
        if ($compared) {
            array_push($totals, ...\array_map(static fn (ReportColumn $column): string => $cell($column, $result->previousTotals[$column->key] ?? null), $counted));
        }
        yield $totals;
    }

    /** @return list<int> the columns a spreadsheet keeps as written: names and references, never read as numbers */
    private static function textColumns(ReportResult $result): array
    {
        return array_keys(array_filter($result->columns, static fn (ReportColumn $column): bool => \in_array($column->kind, [ReportColumnKind::Label, ReportColumnKind::Choice], true)));
    }

    private static function heading(ReportColumn $column): string
    {
        if ([] === $column->params) {
            return $column->key;
        }

        return $column->key.'('.implode(',', \array_map(static fn (string $name, int $value): string => $name.'='.$value, array_keys($column->params), $column->params)).')';
    }

    private static function cell(string|int|null $value): string
    {
        return null === $value ? '' : (string) $value;
    }
}
