<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Module\Invoices\Infrastructure\Doctrine\InvoiceRules;
use App\Module\Invoices\Infrastructure\Watch\InvoiceWatch;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What a home page and a list read of the documents each comes from an index: a document's row is wide (its parties and
 * taxes are kept in it as they were issued), so a count or a sum that reads the whole table reads hundreds of megabytes
 * for a shop with a hundred thousand of them (`make load`). Nothing else fails when an index and the statement it serves
 * drift apart: the figure still comes, seconds later.
 */
final class DocumentReadIndexesTest extends KernelTestCase
{
    private const string COMPANY = '01a0ecf8-8931-7d54-9164-5792991ac309';

    /** @return iterable<string, array{string, string, string, string}> */
    public static function reads(): iterable
    {
        yield 'what a period invoiced' => ['invoice', 'idx_invoice_company_issued', 'Index Cond: ((company_id = ', "SELECT SUM(total_net) FROM invoice i WHERE i.company_id = :company AND i.issue_date >= '2026-12-01' AND i.issue_date < '2027-01-01'"];
        yield 'what a period took' => ['payment', 'idx_payment_company_date', 'Index Cond: ((company_id = ', "SELECT SUM(amount) FROM payment p WHERE p.company_id = :company AND p.payment_date >= '2026-12-01' AND p.payment_date < '2027-01-01'"];
        foreach (['invoice' => 'customer_id', 'quote' => 'customer_id', 'delivery_note' => 'customer_id'] as $table => $joined) {
            yield "the {$table}s of each state" => [$table, "idx_{$table}_company_status", 'Index Only Scan', "SELECT d.status, COUNT(d.id) FROM $table d JOIN customer c ON c.id = d.$joined WHERE d.company_id = :company GROUP BY d.status"];
            yield "how many {$table}s a list holds" => [$table, "idx_{$table}_company_status", 'Index Only Scan', "SELECT COUNT(DISTINCT d.id) FROM $table d JOIN customer c ON c.id = d.$joined WHERE d.company_id = :company"];
        }
        yield 'the purchase_orders of each state' => ['purchase_order', 'idx_purchase_order_company_status', 'Index Only Scan', 'SELECT o.status, COUNT(o.id) FROM purchase_order o WHERE o.company_id = :company GROUP BY o.status'];
        yield 'how many invoices are late' => ['invoice', 'idx_invoice_open_due', 'Index Only Scan', "SELECT COUNT(i.id) FROM invoice i JOIN customer c ON c.id = i.customer_id WHERE i.company_id = :company AND i.document_type = 'invoice' AND i.status IN ('issued', 'partially_paid') AND i.amount_due > 0 AND i.due_date IS NOT NULL AND i.due_date < '2026-12-26'"];
        // Asked at every issue under the series' lock, and nearly always empty, which the planner cannot know: only an
        // index in the order asked for keeps it from walking the company's invoices by their day.
        yield 'the invoices not chained yet, as they were issued' => ['invoice', 'idx_invoice_unsealed', 'Presorted Key: issue_date', "SELECT * FROM invoice WHERE company_id = :company AND establishment_id = :company AND document_type = 'invoice' AND number IS NOT NULL AND chain_hash IS NULL ORDER BY issue_date, LENGTH(number), number, id LIMIT 200"];
        foreach (['invoice', 'quote', 'delivery_note', 'purchase_order'] as $table) {
            yield "the newest {$table}s first" => [$table, "idx_{$table}_company_created", 'Index Scan Backward', "SELECT * FROM $table WHERE company_id = :company ORDER BY created_at DESC, id DESC LIMIT 25"];
        }
    }

    #[DataProvider('reads')]
    public function testTheReadIsAnsweredByItsIndex(string $table, string $index, string $how, string $sql): void
    {
        $plan = $this->plan($table, $index, $sql, ['company' => self::COMPANY]);

        self::assertStringContainsString($index, $plan, $plan);
        self::assertStringContainsString($how, $plan, $plan);
        self::assertStringNotContainsString('Seq Scan on '.$table.' ', $plan, $plan);
    }

    /**
     * Which taxes of a breakdown are VATs is asked of each invoice kept, of its own lines: the planner counts a hundred
     * taxes in every breakdown, and once chose to read every line of every company rather than ask so many times.
     */
    public function testTheVatsOfABreakdownAreAskedOfTheInvoicesOwnLines(): void
    {
        $plan = $this->plan('invoice', 'idx_invoice_company_issued', "SELECT t ->> 'code' FROM invoice i CROSS JOIN LATERAL jsonb_array_elements(i.tax_breakdown) t ".InvoiceRules::VAT_AMONG_BREAKDOWN." WHERE i.company_id = :company AND i.issue_date >= '2026-12-01'", ['company' => self::COMPANY, 'vat' => 'vat']);

        self::assertStringContainsString('->  Limit', $plan, $plan);
        self::assertStringNotContainsString('Hash', $plan, $plan);
    }

    /**
     * The products no longer sold are those missing from one set, the products sold since the day: worked out once,
     * whatever the number of products. Asked of each product in turn, it compared every product with every line sold.
     */
    public function testTheProductsSoldAreWorkedOutOnceForAllOfThem(): void
    {
        $plan = $this->plan('invoice', 'idx_invoice_company_issued', 'SELECT COUNT(*) FROM ('.InvoiceWatch::unsoldFrom().') unsold', [
            'company' => self::COMPANY,
            'since' => '2026-09-01',
            'type' => InvoiceType::Invoice->value,
            'sold' => InvoiceRules::ISSUED_STATUSES,
        ], ['sold' => ArrayParameterType::STRING]);

        self::assertStringNotContainsString('SubPlan', $plan, $plan);
        self::assertStringContainsString('idx_invoice_company_issued', $plan, $plan);
    }

    /**
     * @param array<string, mixed>              $parameters
     * @param array<string, ArrayParameterType> $types
     */
    private function plan(string $table, string $index, string $sql, array $parameters, array $types = []): string
    {
        self::bootKernel();
        // The schema's owner, who alone may drop an index; the application's role may not.
        $connection = static::getContainer()->get('doctrine.dbal.owner_connection');
        self::assertInstanceOf(Connection::class, $connection);

        $connection->beginTransaction();
        try {
            // As OpenInvoiceIndexTest does: a test table is tiny, so reading it whole is forbidden, and every other
            // index is dropped inside this transaction, which rolls back, so only an index the query fits can answer.
            // The primary key goes too: walking the whole of it costs an almost empty table no more than the right index.
            $connection->executeStatement('SET LOCAL enable_seqscan = off');
            $connection->executeStatement('SET LOCAL enable_bitmapscan = off');
            $connection->executeStatement('SET LOCAL enable_sort = off');
            foreach ($connection->fetchFirstColumn(
                'SELECT c.relname FROM pg_index x JOIN pg_class c ON c.oid = x.indexrelid
                  WHERE x.indrelid = CAST(:table AS regclass) AND NOT x.indisprimary AND c.relname <> :index',
                ['table' => $table, 'index' => $index],
            ) as $other) {
                self::assertIsString($other);
                $connection->executeStatement('DROP INDEX '.$other);
            }
            $connection->executeStatement("ALTER TABLE $table DROP CONSTRAINT {$table}_pkey CASCADE");
            $plan = '';
            foreach ($connection->fetchFirstColumn('EXPLAIN '.$sql, $parameters, $types) as $line) {
                self::assertIsString($line);
                $plan .= $line."\n";
            }

            return $plan;
        } finally {
            $connection->rollBack();
        }
    }
}
