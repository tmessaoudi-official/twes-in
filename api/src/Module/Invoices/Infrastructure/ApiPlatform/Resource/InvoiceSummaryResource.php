<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\ApiPlatform\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\Module\Invoices\Application\InvoiceSummary;
use App\Module\Invoices\Infrastructure\ApiPlatform\State\Provider\InvoiceSummaryProvider;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

/**
 * The home page's figures of the company's invoices, read with invoice.summary.read (reading the invoices is not
 * enough), every one worked out by the API on the company's day: what is still to collect and how late, the invoices to
 * chase, the payments of the last six months and the VAT invoiced this month.
 */
#[ApiResource(
    shortName: 'InvoiceSummary',
    operations: [
        new Get(
            uriTemplate: '/companies/{companyId}/invoice-summary',
            provider: InvoiceSummaryProvider::class,
            security: 'is_granted("ROLE_USER")',
            normalizationContext: ['groups' => [self::READ], AbstractObjectNormalizer::SKIP_NULL_VALUES => false, AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true],
        ),
    ],
)]
final class InvoiceSummaryResource
{
    public const string READ = 'invoice_summary:read';
    private const array TEXT = ['type' => 'string'];

    #[ApiProperty(identifier: false)]
    #[Groups([self::READ])]
    public string $currency = '';

    #[Groups([self::READ])]
    public int $currencyScale = 2;

    /** The company's day the figures were worked out on, YYYY-MM-DD. */
    #[Groups([self::READ])]
    public string $today = '';

    /** What the issued and partly paid invoices still have due. */
    #[Groups([self::READ])]
    public string $outstanding = '0';

    #[Groups([self::READ])]
    public string $notYetDue = '0';

    /** What is due from invoices whose due day is before today. */
    #[Groups([self::READ])]
    public string $overdue = '0';

    #[Groups([self::READ])]
    public int $overdueCount = 0;

    /** How many days late the latest invoice is; null when none is. */
    #[ApiProperty(schema: ['type' => ['integer', 'null']])]
    #[Groups([self::READ])]
    public ?int $oldestOverdueDays = null;

    /**
     * What is still due by lateness, where the company cuts it (AgedBalanceSettings' home bounds): `not_due`, then
     * `late_1` to `late_3`, one fewer for each two equal bounds, each with the days `from` and `to` it holds, and
     * `late_last`, past the days `after`.
     *
     * @var list<array{bucket: string, params: \ArrayObject<string, int>, amount: string, count: int}>
     */
    #[ApiProperty(schema: [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['bucket', 'params', 'amount', 'count'],
            'properties' => [
                'bucket' => ['type' => 'string', 'pattern' => '^(not_due|late_[1-3]|late_last)$'],
                'params' => [
                    'type' => 'object',
                    'properties' => ['from' => ['type' => 'integer'], 'to' => ['type' => 'integer'], 'after' => ['type' => 'integer']],
                    'additionalProperties' => false,
                ],
                'amount' => self::TEXT,
                'count' => ['type' => 'integer'],
            ],
        ],
    ])]
    #[Groups([self::READ])]
    public array $aging = [];

    /**
     * The first four invoices to chase: the late ones, the latest first, then those due within a week. `daysLate` is
     * negative for a due day still ahead.
     *
     * @var list<array{invoiceId: string, number: string, customerName: string, dueDate: string, amountDue: string, daysLate: int}>
     */
    #[ApiProperty(schema: [
        'type' => 'array',
        'items' => [
            'type' => 'object',
            'required' => ['invoiceId', 'number', 'customerName', 'dueDate', 'amountDue', 'daysLate'],
            'properties' => [
                'invoiceId' => self::TEXT,
                'number' => self::TEXT,
                'customerName' => self::TEXT,
                'dueDate' => self::TEXT,
                'amountDue' => self::TEXT,
                'daysLate' => ['type' => 'integer'],
            ],
        ],
    ])]
    #[Groups([self::READ])]
    public array $toChase = [];

    /** How many invoices there are to chase, and what they have due, beyond the four shown. */
    #[Groups([self::READ])]
    public int $toChaseCount = 0;

    #[Groups([self::READ])]
    public string $toChaseAmount = '0';

    /** @var list<array{month: string, amount: string}> */
    #[ApiProperty(schema: [
        'type' => 'array',
        'items' => ['type' => 'object', 'required' => ['month', 'amount'], 'properties' => ['month' => self::TEXT, 'amount' => self::TEXT]],
    ])]
    #[Groups([self::READ])]
    public array $collected = [];

    /** @var list<array{code: string, rate: string, name: ?string, amount: string}> */
    #[ApiProperty(schema: [
        'type' => 'array',
        'items' => ['type' => 'object', 'required' => ['code', 'rate', 'name', 'amount'], 'properties' => ['code' => self::TEXT, 'rate' => self::TEXT, 'name' => ['type' => ['string', 'null']], 'amount' => self::TEXT]],
    ])]
    #[Groups([self::READ])]
    public array $vat = [];

    #[Groups([self::READ])]
    public string $vatTotal = '0';

    /** What was invoiced before tax so far this month, credit notes taken off, and over the same days of last month. */
    #[Groups([self::READ])]
    public string $invoicedMonth = '0';

    #[Groups([self::READ])]
    public string $invoicedLastMonth = '0';

    /** What was paid so far this month, and over the same days of last month. */
    #[Groups([self::READ])]
    public string $collectedMonth = '0';

    #[Groups([self::READ])]
    public string $collectedLastMonth = '0';

    /** What the lines with a frozen cost sold for less that cost this month; null without product.cost.read or while no line has a cost. */
    #[ApiProperty(schema: ['type' => ['string', 'null']])]
    #[Groups([self::READ])]
    public ?string $margin = null;

    #[ApiProperty(schema: ['type' => ['string', 'null']])]
    #[Groups([self::READ])]
    public ?string $marginLastMonth = null;

    /** What those lines sold for, the part of the month's invoicing the margin speaks of; null when the margin is. */
    #[ApiProperty(schema: ['type' => ['string', 'null']])]
    #[Groups([self::READ])]
    public ?string $marginBasis = null;

    /** Whether the reader may see costs: the margin card is drawn for them only, with a note while it is blank. */
    #[Groups([self::READ])]
    public bool $costsVisible = false;

    /** What the documents issued so far this month kept back for the tax office, and over the same days of last month. */
    #[Groups([self::READ])]
    public string $withheldMonth = '0';

    #[Groups([self::READ])]
    public string $withheldLastMonth = '0';

    public static function of(InvoiceSummary $summary): self
    {
        $resource = new self();
        $resource->currency = $summary->currency;
        $resource->currencyScale = $summary->currencyScale;
        $resource->today = $summary->today;
        $resource->outstanding = $summary->outstanding;
        $resource->notYetDue = $summary->notYetDue;
        $resource->overdue = $summary->overdue;
        $resource->overdueCount = $summary->overdueCount;
        $resource->oldestOverdueDays = $summary->oldestOverdueDays;
        $resource->aging = \array_map(static fn (array $bucket): array => ['params' => new \ArrayObject($bucket['params'])] + $bucket, $summary->aging);
        $resource->toChase = $summary->toChase;
        $resource->toChaseCount = $summary->toChaseCount;
        $resource->toChaseAmount = $summary->toChaseAmount;
        $resource->collected = $summary->collected;
        $resource->vat = $summary->vat;
        $resource->vatTotal = $summary->vatTotal;
        $resource->invoicedMonth = $summary->invoicedMonth;
        $resource->invoicedLastMonth = $summary->invoicedLastMonth;
        $resource->collectedMonth = $summary->collectedMonth;
        $resource->collectedLastMonth = $summary->collectedLastMonth;
        $resource->margin = $summary->margin;
        $resource->marginLastMonth = $summary->marginLastMonth;
        $resource->marginBasis = $summary->marginBasis;
        $resource->costsVisible = $summary->costsVisible;
        $resource->withheldMonth = $summary->withheldMonth;
        $resource->withheldLastMonth = $summary->withheldLastMonth;

        return $resource;
    }
}
