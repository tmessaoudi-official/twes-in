<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\Http;

use ApiPlatform\Validator\Exception\ValidationException;
use App\ImportExport\Application\ImportCatalogue;
use App\ImportExport\Application\ImportDefaults;
use App\ImportExport\Application\ImportMode;
use App\ImportExport\Application\Notation\DayOrder;
use App\ImportExport\Application\Notation\DecimalMark;
use App\ImportExport\Application\Notation\ImportNotation;
use App\ImportExport\Application\UnknownImportSubject;
use App\Shared\Application\Spreadsheet\SpreadsheetFormat;
use App\Shared\Application\Spreadsheet\SpreadsheetReader;
use App\Shared\Application\Spreadsheet\TextEncoding;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Shared\Infrastructure\Http\ReceivedFile;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Reads a request sending a file to import or preview (docs/SPEC.md § 7, 2026-09-17 and 2026-09-19): `file` a .csv or
 * .xlsx, `mode` create or upsert, `dryRun` 1 for the preview, `switches[]` each switch of the subject ticked,
 * `choices[<switch>]` the answer of a switch that is a choice (the company's when none is sent, else its first),
 * `encoding`, `decimalMark` and `dayOrder` a CSV's own (the company's when none is sent), `pairing` a JSON object pairing
 * the file's own headings with column keys ('' for a column ignored), sent whole because a heading may hold any
 * character a form field's name would lose. Whether the file is run at once or as a job, it is checked here alike.
 */
final readonly class ImportRequests
{
    /** A file of a format the import does not read, refused on the file. */
    public const string FILE_FORMAT = 'file_format';
    /** A value only the screen builds that is none the import offers, refused on its field. */
    public const string NOT_OFFERED = 'unknown_choice';

    public function __construct(
        private ImportCatalogue $catalogue,
        private SpreadsheetReader $reader,
        private CompanyGuard $guard,
        private ImportDefaults $defaults,
    ) {
    }

    /**
     * @throws NotFoundHttpException for a subject no import offers
     * @throws ValidationException   for a file or an option refused, on its field
     */
    public function read(string $companyId, string $subject, Request $request): ImportOrder
    {
        try {
            $declaration = $this->catalogue->declaration($subject);
            $company = $this->guard->companyForActing(CompanyPath::identifier(['companyId' => $companyId], 'companyId'), $declaration->permission());
            $columns = $this->catalogue->subject($subject, $company);
        } catch (UnknownImportSubject $unknown) {
            throw new NotFoundHttpException($unknown->getMessage(), $unknown);
        }

        $file = ReceivedFile::of($request);
        $format = SpreadsheetFormat::ofFilename($file->getClientOriginalName())
            ?? throw DomainRule::refused(ReceivedFile::PART, 'An import reads a .csv or a .xlsx file.', self::FILE_FORMAT);
        $mode = ImportMode::tryFrom($request->request->getString('mode', ImportMode::Create->value)) ?? throw self::notOffered('mode');
        // A file whose rows are only ever added offers no update: asked for one, it is refused rather than run as a create.
        if (ImportMode::Upsert === $mode && !$declaration->updates()) {
            throw self::notOffered('mode');
        }

        // A CSV's encoding, as the person chose it; none chosen is found on the file. A workbook has none to choose.
        $chosen = $request->request->getString('encoding');
        $encoding = '' === $chosen ? null : TextEncoding::tryFrom($chosen);
        if ('' !== $chosen && null === $encoding) {
            throw self::notOffered('encoding');
        }
        $encoding = SpreadsheetFormat::Csv === $format ? ($encoding ?? $this->reader->encodingOf($file->getPathname(), $format)) : null;
        // A CSV's notation, as the person chose it for this file; none chosen is the company's. A workbook's numbers and
        // days are cells of their own, read in none.
        $mark = $request->request->getString('decimalMark');
        $decimals = '' === $mark ? null : (DecimalMark::tryFrom($mark) ?? throw self::notOffered('decimalMark'));
        $order = $request->request->getString('dayOrder');
        $days = '' === $order ? null : (DayOrder::tryFrom($order) ?? throw self::notOffered('dayOrder'));
        $notation = new ImportNotation();
        if (SpreadsheetFormat::Csv === $format) {
            $companys = $this->defaults->notation($company);
            $notation = new ImportNotation($decimals ?? $companys->decimals, $days ?? $companys->days);
        }

        $switches = [];
        foreach ($request->request->all('switches') as $switch) {
            if (!\is_string($switch)) {
                throw self::notOffered('switches');
            }
            $switches[] = $switch;
        }
        $named = [];
        foreach ($request->request->all('choices') as $key => $answer) {
            if (!\is_string($answer)) {
                throw self::notOffered('choices');
            }
            $named[(string) $key] = $answer;
        }
        $answers = $columns->chosen($named, $this->defaults->of($company, $columns)) ?? throw self::notOffered('choices');
        $pairing = $this->pairing($request->request->getString('pairing')) ?? throw self::notOffered('pairing');
        // The file's bytes, so the same file sent again is known whatever it is named; bytes that cannot be read back
        // did not arrive whole.
        $contentHash = hash_file('sha256', $file->getPathname())
            ?: throw DomainRule::refused(ReceivedFile::PART, 'The file could not be read back.', ReceivedFile::NOT_RECEIVED);

        return new ImportOrder($declaration, $columns, $company, $format, $encoding, $notation, $mode, $request->request->getBoolean('dryRun'), $switches, $answers, $pairing, $contentHash);
    }

    /**
     * A JSON object of headings to column keys, every value a string; none sent is no pairing.
     *
     * @return array<string, string>|null null when it is anything else
     */
    private function pairing(string $sent): ?array
    {
        if ('' === $sent) {
            return [];
        }
        try {
            $decoded = json_decode($sent, true, 2, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        // An object decodes to an array with string keys; a list, or an empty one, is told apart by its opening brace.
        if (!\is_array($decoded) || !str_starts_with(ltrim($sent), '{')) {
            return null;
        }
        $pairing = [];
        foreach ($decoded as $heading => $column) {
            if (!\is_string($column)) {
                return null;
            }
            $pairing[(string) $heading] = $column;
        }

        return $pairing;
    }

    /** A value only the screen builds (the mode, an encoding, a switch, a choice, the pairing), refused on its field. */
    private static function notOffered(string $field): ValidationException
    {
        return DomainRule::refused($field, \sprintf('The %s sent is not one this import offers.', $field), self::NOT_OFFERED);
    }
}
