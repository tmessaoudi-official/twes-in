<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Watch;

use App\Fiscal\Infrastructure\TaxUse\LeftOutTaxes;
use App\Module\Invoices\Application\InstrumentWatchSettings;
use App\Module\Invoices\Application\InvoiceWatchSettings;
use App\Module\Invoices\Domain\ValueObject\InstrumentStatus;
use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\InvoicePermission;
use App\Module\Invoices\Infrastructure\Doctrine\InvoiceRules;
use App\Module\Invoices\Infrastructure\Module\InvoicesModule;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Shared\Infrastructure\Doctrine\KeptRecords;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Watch\Application\DeclaresWatch;
use App\Watch\Application\WatchItem;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * What the invoices put on « À surveiller » (docs/SPEC.md § 7, 2026-09-24 12:10): each customer with invoices late
 * past the threshold, each good that has not been sold for as long, and each cheque or traite whose day has come and
 * is still held or deposited (§ 7, 2026-10-05). Late means what the overdue filter of the invoices list means, so the
 * link from here shows the same invoices. And each draft invoice its issue would refuse for a tax its customer's regime or
 * the company's own leaves out (FC#32): read from the drafts as they stand, so a draft made after the regime changed is
 * kept as well, until its taxes are corrected.
 */
final readonly class InvoiceWatch implements DeclaresWatch
{
    public const string LATE_CUSTOMER = 'invoices.late_customer';
    public const string UNSOLD_PRODUCTS = 'invoices.unsold_products';
    public const string INSTRUMENTS_DUE = 'invoices.instruments_due';
    public const string REGIME_REFUSES_TAX = 'invoices.regime_refuses_tax';

    /**
     * The taxes a draft invoice charges, on the lines it sells and on itself, which its issue checks against the regimes:
     * a line giving a deposit back takes off what the deposit charged, whatever they now say.
     */
    private const string DRAFT_TAX_IDS = 'SELECT t.tax_component_id FROM invoice_line l JOIN invoice_line_tax t ON t.line_id = l.id WHERE l.invoice_id = i.id AND l.deducts_invoice_id IS NULL
                                          UNION ALL SELECT d.tax_component_id FROM invoice_tax d WHERE d.invoice_id = i.id';

    /** A draft invoice, never a credit note, which gives back what its invoice charged whatever the regimes now say. */
    private const string REFUSED_DRAFTS = 'FROM invoice i JOIN customer c ON c.id = i.customer_id
                                           WHERE i.company_id = :company AND i.status = :draft AND i.document_type = :type';

    /**
     * An instrument still promising money whose day falls within the company's days ahead (InstrumentWatchSettings,
     * seven by default: « cheques and traites due this week ») or has passed: the count and the rows read the same
     * condition, and it is the
     * `(company, status, due_on)` index's own order, so the number never reads an invoice.
     */
    public const string INSTRUMENTS_WHERE = 'pi.company_id = :company AND pi.status IN (:open) AND pi.due_on <= :until';

    /** What late means, shared by the count and the rows so the number on the home is the number of rows behind it. */
    public const string LATE_WHERE = 'i.company_id = :company AND i.document_type = :type AND '.InvoiceRules::OPEN.' AND i.due_date < :cutoff';

    public function __construct(private Connection $connection, private ReadSetting $settings, private LeftOutTaxes $leftOut)
    {
    }

    public function key(): string
    {
        return 'invoices';
    }

    public function module(): string
    {
        return InvoicesModule::KEY;
    }

    public function permission(): string
    {
        return InvoicePermission::READ;
    }

    public function kinds(): array
    {
        return [self::REGIME_REFUSES_TAX, self::INSTRUMENTS_DUE, self::LATE_CUSTOMER, self::UNSOLD_PRODUCTS];
    }

    public function changedBy(): array
    {
        return ['invoice', 'payment_instrument', 'customer', 'product', 'setting', 'company'];
    }

    public function count(string $kind, Company $company, \DateTimeImmutable $today): int
    {
        [$sql, $params, $types] = match ($kind) {
            // The customers kept: a customer merged into another counts as the one kept, so only the customer each
            // invoice names is joined, by its key, for the one it points at; the names are the page's business.
            self::LATE_CUSTOMER => ['SELECT COUNT(*) FROM (SELECT 1 FROM invoice i JOIN customer cn ON cn.id = i.customer_id WHERE '.self::LATE_WHERE.' GROUP BY '.KeptRecords::id('cn').') late', ...$this->lateBindings($company, $today)],
            self::UNSOLD_PRODUCTS => ['SELECT COUNT(*) FROM ('.self::unsoldFrom().') unsold', ...$this->unsoldBindings($company, $today)],
            self::INSTRUMENTS_DUE => ['SELECT COUNT(*) FROM payment_instrument pi WHERE '.self::INSTRUMENTS_WHERE, ...$this->dueBindings($company, $today)],
            self::REGIME_REFUSES_TAX => ['SELECT COUNT(*) '.self::REFUSED_DRAFTS.' AND '.LeftOutTaxes::any(self::DRAFT_TAX_IDS, 'c.tax_regime_id'), $this->refusedBindings($company), []],
            default => throw new \LogicException(\sprintf('The invoices watch has no %s.', $kind)),
        };

        return (int) self::text($this->connection->fetchOne($sql, $params, $types));
    }

    public function page(string $kind, Company $company, \DateTimeImmutable $today, PageRequest $request): Page
    {
        $total = $this->count($kind, $company, $today);
        if (0 === $total) {
            return new Page([], 0, $request);
        }
        $paging = ['limit' => $request->size, 'offset' => $request->offset()];

        return match ($kind) {
            self::LATE_CUSTOMER => $this->lateCustomers($company, $today, $paging, $total, $request),
            self::UNSOLD_PRODUCTS => $this->unsoldProducts($company, $today, $paging, $total, $request),
            self::INSTRUMENTS_DUE => $this->instrumentsDue($company, $today, $paging, $total, $request),
            self::REGIME_REFUSES_TAX => $this->refusedDrafts($company, $paging, $total, $request),
            default => throw new \LogicException(\sprintf('The invoices watch has no %s.', $kind)),
        };
    }

    /**
     * @param array{limit: int, offset: int} $paging
     *
     * @return Page<WatchItem>
     */
    private function lateCustomers(Company $company, \DateTimeImmutable $today, array $paging, int $total, PageRequest $request): Page
    {
        [$params, $types] = $this->lateBindings($company, $today);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT c.id AS customer_id, c.name, COUNT(*) AS invoices, SUM(i.amount_due) AS amount, MIN(i.due_date) AS oldest
               FROM invoice i '.KeptRecords::join('customer', 'i.customer_id', 'c', 'cn', required: true).'
              WHERE '.self::LATE_WHERE.'
              GROUP BY c.id, c.name
              ORDER BY MIN(i.due_date), c.name, c.id
              LIMIT :limit OFFSET :offset',
            $params + $paging,
            $types,
        );

        return new Page(\array_map(static fn (array $row): WatchItem => new WatchItem(self::LATE_CUSTOMER, self::text($row['customer_id']), [
            'customer' => self::text($row['name']),
            'invoices' => (int) self::text($row['invoices']),
            'amount' => self::text($row['amount']),
            'currency' => $company->getCurrency(),
            'days' => (int) new \DateTimeImmutable(self::text($row['oldest']))->diff($today)->days,
        ]), $rows), $total, $request);
    }

    /**
     * Goods only: a service not sold is no stock sitting anywhere. A product younger than the threshold has not had
     * the time to be sold, and one switched off is not offered any more. Each row says how long it has gone unsold, from
     * its last sale, or from the day it was created when it never sold. The rows are in reference order: the last sale of
     * every candidate is a read of its whole sales history, so it is worked out for the page's products alone.
     *
     * @param array{limit: int, offset: int} $paging
     *
     * @return Page<WatchItem>
     */
    private function unsoldProducts(Company $company, \DateTimeImmutable $today, array $paging, int $total, PageRequest $request): Page
    {
        [$params, $types] = $this->unsoldBindings($company, $today);
        $rows = $this->connection->fetchAllAssociative(
            self::unsoldFrom().' ORDER BY p.reference, p.id LIMIT :limit OFFSET :offset',
            $params + $paging,
            $types,
        );
        $lastSold = [] === $rows ? [] : $this->connection->fetchAllKeyValue(
            'SELECT '.KeptRecords::id('sold').', MAX(i.issue_date)
               FROM invoice_line l JOIN invoice i ON i.id = l.invoice_id JOIN product sold ON sold.id = l.product_id
              WHERE i.company_id = :company AND '.KeptRecords::among('l.product_id', 'product', ':products', list: true).'
                AND i.document_type = :type AND i.status IN (:sold)
              GROUP BY '.KeptRecords::id('sold'),
            ['company' => $params['company'], 'products' => array_column($rows, 'id'), 'type' => $params['type'], 'sold' => $params['sold']],
            ['products' => ArrayParameterType::STRING, 'sold' => ArrayParameterType::STRING],
        );

        return new Page(\array_map(static function (array $row) use ($lastSold, $today): WatchItem {
            $id = self::text($row['id']);
            $since = new \DateTimeImmutable(self::text($lastSold[$id] ?? $row['created']));

            return new WatchItem(self::UNSOLD_PRODUCTS, $id, [
                'product' => self::text($row['name']),
                'reference' => self::text($row['reference']),
                'days' => (int) $since->diff($today)->days,
            ]);
        }, $rows), $total, $request);
    }

    /**
     * One row per instrument, the oldest day first, each leading to its invoice, where it is deposited and cashed. A row
     * says how many days past its day it is, negative while the day is still ahead, 0 on the day itself.
     *
     * @param array{limit: int, offset: int} $paging
     *
     * @return Page<WatchItem>
     */
    private function instrumentsDue(Company $company, \DateTimeImmutable $today, array $paging, int $total, PageRequest $request): Page
    {
        [$params, $types] = $this->dueBindings($company, $today);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT pi.id, pi.invoice_id, pi.kind, pi.number, pi.bank, pi.amount, pi.due_on, i.number AS invoice, c.name
               FROM payment_instrument pi
               JOIN invoice i ON i.id = pi.invoice_id
               '.KeptRecords::join('customer', 'i.customer_id', 'c', 'cn', required: true).'
              WHERE '.self::INSTRUMENTS_WHERE.'
              ORDER BY pi.due_on, pi.id
              LIMIT :limit OFFSET :offset',
            $params + $paging,
            $types,
        );

        return new Page(\array_map(static fn (array $row): WatchItem => new WatchItem(self::INSTRUMENTS_DUE, self::text($row['invoice_id']), [
            'customer' => self::text($row['name']),
            'invoice' => self::text($row['invoice']),
            'kind' => self::text($row['kind']),
            'number' => Rows::textOrNull($row['number']) ?? '',
            'bank' => Rows::textOrNull($row['bank']) ?? '',
            'amount' => self::text($row['amount']),
            'currency' => $company->getCurrency(),
            'days' => self::daysPast(new \DateTimeImmutable(self::text($row['due_on'])), $today),
        ]), $rows), $total, $request);
    }

    /**
     * @param array{limit: int, offset: int} $paging
     *
     * @return Page<WatchItem>
     */
    private function refusedDrafts(Company $company, array $paging, int $total, PageRequest $request): Page
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT i.id, c.name, '.LeftOutTaxes::codes(self::DRAFT_TAX_IDS, 'c.tax_regime_id').' AS taxes '.self::REFUSED_DRAFTS.'
                AND '.LeftOutTaxes::any(self::DRAFT_TAX_IDS, 'c.tax_regime_id').'
              ORDER BY c.name, i.id
              LIMIT :limit OFFSET :offset',
            $this->refusedBindings($company) + $paging,
        );

        return new Page(\array_map(static fn (array $row): WatchItem => new WatchItem(self::REGIME_REFUSES_TAX, self::text($row['id']), [
            'customer' => self::text($row['name']),
            'taxes' => self::text($row['taxes']),
        ]), $rows), $total, $request);
    }

    /** @return array<string, string> */
    private function refusedBindings(Company $company): array
    {
        return ['company' => $company->getId()->toRfc4122(), 'draft' => InvoiceStatus::Draft->value, 'type' => InvoiceType::Invoice->value, ...$this->leftOut->parameters($company)];
    }

    private static function daysPast(\DateTimeImmutable $day, \DateTimeImmutable $today): int
    {
        $apart = $day->diff($today);

        return $apart->invert ? -(int) $apart->days : (int) $apart->days;
    }

    /** @return array{array<string, mixed>, array<string, ArrayParameterType>} */
    private function dueBindings(Company $company, \DateTimeImmutable $today): array
    {
        return [
            [
                'company' => $company->getId()->toRfc4122(),
                'open' => [InstrumentStatus::Held->value, InstrumentStatus::Deposited->value],
                'until' => $today->modify('+'.($this->days($company, InstrumentWatchSettings::DAYS) - 1).' days')->format('Y-m-d'),
            ],
            ['open' => ArrayParameterType::STRING],
        ];
    }

    /** @return array{array<string, mixed>, array<string, ArrayParameterType>} */
    private function lateBindings(Company $company, \DateTimeImmutable $today): array
    {
        $days = $this->days($company, InvoiceWatchSettings::LATE_AFTER_DAYS);

        return [
            [
                'company' => $company->getId()->toRfc4122(),
                'type' => InvoiceType::Invoice->value,
                'open' => InvoiceRules::OPEN_STATUSES,
                'cutoff' => $today->modify("-$days days")->format('Y-m-d'),
            ],
            ['open' => ArrayParameterType::STRING],
        ];
    }

    /**
     * The products to list, unordered and unpaged: the count wraps it and the page orders and cuts it. What was sold since
     * the threshold is one set of the records kept, which the products are held against: asked of each product in turn,
     * every one of them would be compared with every line sold since.
     */
    public static function unsoldFrom(): string
    {
        return "SELECT p.id, p.name, p.reference, CAST(p.created_at AS date) AS created
                  FROM product p
                 WHERE p.company_id = :company AND p.is_active AND p.kind = 'goods' AND p.created_at < :since
                   AND NOT EXISTS (
                       SELECT 1 FROM invoice i JOIN invoice_line l ON l.invoice_id = i.id JOIN product s ON s.id = l.product_id
                        WHERE i.company_id = :company AND ".KeptRecords::id('s').' = p.id AND i.document_type = :type AND i.status IN (:sold) AND i.issue_date >= :since
                   )';
    }

    /** @return array{array<string, mixed>, array<string, ArrayParameterType>} */
    private function unsoldBindings(Company $company, \DateTimeImmutable $today): array
    {
        $days = $this->days($company, InvoiceWatchSettings::UNSOLD_AFTER_DAYS);

        return [
            [
                'company' => $company->getId()->toRfc4122(),
                'since' => $today->modify("-$days days")->format('Y-m-d'),
                'type' => InvoiceType::Invoice->value,
                'sold' => InvoiceRules::ISSUED_STATUSES,
            ],
            ['sold' => ArrayParameterType::STRING],
        ];
    }

    private function days(Company $company, string $key): int
    {
        $value = $this->settings->value(new SettingContext($company), $key);

        return \is_int($value) ? $value : throw new \LogicException(\sprintf('%s is not an integer.', $key));
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : throw new \LogicException('A column the query names came back empty.');
    }
}
