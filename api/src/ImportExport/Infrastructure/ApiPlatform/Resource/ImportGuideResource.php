<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\ImportExport\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\ImportExport\Application\Notation\DayOrder;
use App\ImportExport\Application\Notation\DecimalMark;
use App\ImportExport\Infrastructure\ApiPlatform\Output\ImportGuideColumn;
use App\ImportExport\Infrastructure\ApiPlatform\Output\ImportGuideSwitch;
use App\ImportExport\Infrastructure\ApiPlatform\State\Provider\ImportGuideProvider;
use App\Shared\Application\Spreadsheet\TextEncoding;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * What the import screen shows beside the template download: this company's file for one subject, column by column,
 * as a person reads it (docs/SPEC.md § 7, 2026-09-17 and 2026-09-19). Asked of whoever may import the subject, and
 * as unknown as the subject itself where its module is off.
 */
#[ApiResource(
    shortName: 'ImportGuide',
    operations: [
        new Get(
            uriTemplate: '/companies/{companyId}/imports/{subject}',
            requirements: ['subject' => '[a-z-]+'],
            provider: ImportGuideProvider::class,
            security: 'is_granted("ROLE_USER")',
            // skip_null_values off: every column carries the same keys, a heading key or a label, never both.
            normalizationContext: ['groups' => [self::READ], 'skip_null_values' => false],
        ),
    ],
)]
final class ImportGuideResource
{
    public const string READ = 'import_guide:read';

    /** What is imported, as its path names it. */
    #[ApiProperty(identifier: false, required: true)]
    #[Groups([self::READ])]
    public string $subject = '';

    /**
     * The columns a row is found again by on a second import — usually one, a pair where one column cannot name a
     * thing on its own, as a quantity of stock is named by its product AND the place it sits in.
     *
     * @var list<string>
     */
    #[ApiProperty(required: true, schema: ['type' => 'array', 'items' => ['type' => 'string']])]
    #[Groups([self::READ])]
    public array $identity = [];

    /**
     * Whether a row naming something already there may update it (« Créer ou mettre à jour »); false for a file whose
     * rows are only ever added, where the import takes `create` alone.
     */
    #[ApiProperty(required: true)]
    #[Groups([self::READ])]
    public bool $updates = true;

    /** The most rows one file may hold, its header excluded; a longer file is refused whole. */
    #[ApiProperty(required: true)]
    #[Groups([self::READ])]
    public int $maxRows = 0;

    /** @var list<ImportGuideColumn> */
    #[ApiProperty(required: true, schema: [
        'type' => 'array',
        'description' => 'In the order the template writes them.',
        'items' => [
            'type' => 'object',
            'required' => ['key', 'required', 'headingKey', 'label', 'example', 'noteKey'],
            'properties' => [
                'key' => ['type' => 'string', 'description' => 'The header cell the file carries, whatever its language.'],
                'required' => ['type' => 'boolean', 'description' => 'Whether the file must have this column, and every row a value in it.'],
                'headingKey' => ['type' => ['string', 'null'], 'description' => 'A key of the screen’s catalogue to translate; null when `label` is set.'],
                'label' => ['type' => ['string', 'null'], 'description' => 'The heading already in the person’s words; null when `headingKey` is set.'],
                'example' => ['type' => ['string', 'null'], 'description' => 'A value in the shape expected, shown beside the download and never in the file.'],
                'noteKey' => ['type' => ['string', 'null'], 'description' => 'A key of the screen’s catalogue saying how to fill the column in.'],
            ],
        ],
    ])]
    #[Groups([self::READ])]
    public array $columns = [];

    /** @var list<ImportGuideSwitch> */
    #[ApiProperty(required: true, schema: [
        'type' => 'array',
        'description' => 'The choices this file offers for one run: a tick, off unless sent in `switches[]` (the screen starts it as `ticked` says), or a choice of answers, `answer` unless another is sent in `choices[<key>]`.',
        'items' => [
            'type' => 'object',
            'required' => ['key', 'labelKey', 'noteKey', 'choices', 'ticked', 'answer'],
            'properties' => [
                'key' => ['type' => 'string', 'description' => 'What the import request names it by.'],
                'labelKey' => ['type' => 'string', 'description' => 'A key of the screen’s catalogue.'],
                'noteKey' => ['type' => ['string', 'null'], 'description' => 'A key of the screen’s catalogue saying when to tick it.'],
                'choices' => [
                    'type' => 'array',
                    'description' => 'Its answers; empty for a tick.',
                    'items' => [
                        'type' => 'object',
                        'required' => ['key', 'labelKey'],
                        'properties' => [
                            'key' => ['type' => 'string', 'description' => 'What `choices[<switch>]` names it by.'],
                            'labelKey' => ['type' => 'string', 'description' => 'A key of the screen’s catalogue.'],
                        ],
                    ],
                ],
                'ticked' => ['type' => 'boolean', 'description' => 'Whether the screen starts this tick ticked, as the company set it; false for a choice.'],
                'answer' => ['type' => ['string', 'null'], 'description' => 'The answer a choice starts on and a request naming none takes: the company’s, else the first; null for a tick.'],
            ],
        ],
    ])]
    #[Groups([self::READ])]
    public array $switches = [];

    /**
     * How a person last paired a file's own headings with these columns, on the latest import that needed it: the
     * screen sends it again with the next file, whose preview shows what it does before anything is kept.
     *
     * @var list<array{heading: string, column: string}>
     */
    #[ApiProperty(required: true, schema: [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['heading', 'column'],
            'properties' => [
                'heading' => ['type' => 'string', 'description' => 'The heading as the file wrote it.'],
                'column' => ['type' => 'string', 'description' => 'The column key it was read as, or an empty string for a column ignored.'],
            ],
        ],
    ])]
    #[Groups([self::READ])]
    public array $lastPairing = [];

    /**
     * Whether the company offers its last pairing again (« Paramètres », import.reuse_last_pairing): off, lastPairing is
     * empty however many files were paired, and the screen says the setting is why.
     */
    #[ApiProperty(required: true)]
    #[Groups([self::READ])]
    public bool $reusesLastPairing = true;

    /**
     * The encoding the company reads its CSV files in first, which the screen starts its choice at; null for one found on
     * the file. A request naming no encoding is still read in the one found, so the screen sends what it shows.
     */
    #[ApiProperty(required: true, schema: ['type' => ['string', 'null'], 'enum' => [TextEncoding::Utf8->value, TextEncoding::Windows1252->value, TextEncoding::Windows1256->value, TextEncoding::Utf16->value, null]])]
    #[Groups([self::READ])]
    public ?string $csvEncoding = null;

    /**
     * The mark the company's CSV files write decimals with, which the screen starts its choice at for one file; a request
     * naming none is read in it.
     */
    #[ApiProperty(required: true, schema: ['type' => 'string', 'enum' => [DecimalMark::Automatic->value, DecimalMark::Point->value, DecimalMark::Comma->value]])]
    #[Groups([self::READ])]
    public string $decimalMark = DecimalMark::Automatic->value;

    /** The order the company's CSV files write a day's parts in, which the screen starts its choice at for one file. */
    #[ApiProperty(required: true, schema: ['type' => 'string', 'enum' => [DayOrder::DayFirst->value, DayOrder::MonthFirst->value, DayOrder::YearFirst->value]])]
    #[Groups([self::READ])]
    public string $dayOrder = DayOrder::DayFirst->value;
}
