<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Infrastructure\Watch;

use App\Fiscal\Infrastructure\TaxUse\LeftOutTaxes;
use App\Module\Quotes\Application\QuoteSettings;
use App\Module\Quotes\Domain\ValueObject\QuoteStatus;
use App\Module\Quotes\Infrastructure\ApiPlatform\Security\QuotePermission;
use App\Module\Quotes\Infrastructure\Module\QuotesModule;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Shared\Infrastructure\Doctrine\KeptRecords;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use App\Watch\Application\DeclaresWatch;
use App\Watch\Application\WatchItem;
use Doctrine\DBAL\Connection;

/**
 * A sent quote still unanswered whose validity ends within the company's days ahead, today included, or has ended:
 * the customer is called back while the price still binds, or asked whether it still wants it once it no longer does.
 * Counted from the company's day, as an order's goods due are, so nothing comes due between two writes. And each draft
 * its send would refuse for a tax its customer's regime or the company's own leaves out (FC#32), until corrected.
 */
final readonly class QuoteWatch implements DeclaresWatch
{
    public const string TO_FOLLOW_UP = 'quote.to_follow_up';
    public const string REGIME_REFUSES_TAX = 'quote.regime_refuses_tax';

    /** The taxes a draft quote carries, all on its lines, which its send checks against the regimes. */
    private const string DRAFT_TAX_IDS = 'SELECT t.tax_component_id FROM quote_line l JOIN quote_line_tax t ON t.line_id = l.id WHERE l.quote_id = q.id';

    private const string REFUSED_DRAFTS = 'FROM quote q JOIN customer c ON c.id = q.customer_id WHERE q.company_id = :company AND q.status = :draft';

    /** What ending means, shared by the count and the rows so the number on the home is the number of rows behind it. */
    private const string ENDING = 'q.company_id = :company AND q.status = :sent AND q.valid_until <= :until';

    public function __construct(private Connection $connection, private ReadSetting $settings, private LeftOutTaxes $leftOut)
    {
    }

    public function key(): string
    {
        return 'quote';
    }

    public function module(): string
    {
        return QuotesModule::KEY;
    }

    /** Whoever may mark a quote accepted or refused follows it up, and corrects a draft's taxes. */
    public function permission(): string
    {
        return QuotePermission::WRITE;
    }

    public function kinds(): array
    {
        return [self::REGIME_REFUSES_TAX, self::TO_FOLLOW_UP];
    }

    /** A quote answered or corrected, the days ahead changed, or a regime. */
    public function changedBy(): array
    {
        return ['quote', 'setting', 'customer', 'company'];
    }

    public function count(string $kind, Company $company, \DateTimeImmutable $today): int
    {
        self::known($kind);
        if (self::REGIME_REFUSES_TAX === $kind) {
            return Rows::int($this->connection->fetchOne('SELECT COUNT(*) '.self::REFUSED_DRAFTS.' AND '.LeftOutTaxes::any(self::DRAFT_TAX_IDS, 'c.tax_regime_id'), $this->refusedBindings($company)));
        }

        return Rows::int($this->connection->fetchOne('SELECT COUNT(*) FROM quote q WHERE '.self::ENDING, $this->bindings($company, $today)));
    }

    public function page(string $kind, Company $company, \DateTimeImmutable $today, PageRequest $request): Page
    {
        $total = $this->count($kind, $company, $today);
        if (0 === $total) {
            return new Page([], 0, $request);
        }
        if (self::REGIME_REFUSES_TAX === $kind) {
            return $this->refusedDrafts($company, $total, $request);
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT q.id, q.number, c.name AS customer, q.valid_until
               FROM quote q '.KeptRecords::join('customer', 'q.customer_id', 'c', 'cn', required: true).'
              WHERE '.self::ENDING.'
              ORDER BY q.valid_until, q.id
              LIMIT :limit OFFSET :offset',
            $this->bindings($company, $today) + ['limit' => $request->size, 'offset' => $request->offset()],
        );

        return new Page(\array_map(static function (array $row) use ($today): WatchItem {
            $until = Rows::text($row['valid_until']);
            $apart = new \DateTimeImmutable($until)->diff($today);

            return new WatchItem(self::TO_FOLLOW_UP, Rows::text($row['id']), [
                'number' => Rows::text($row['number']),
                'customer' => Rows::text($row['customer']),
                'validUntil' => $until,
                // Days since it ended: negative while it still binds, as a cheque's days to its day are.
                'days' => $apart->invert ? -(int) $apart->days : (int) $apart->days,
            ]);
        }, $rows), $total, $request);
    }

    /** @return Page<WatchItem> */
    private function refusedDrafts(Company $company, int $total, PageRequest $request): Page
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT q.id, c.name, '.LeftOutTaxes::codes(self::DRAFT_TAX_IDS, 'c.tax_regime_id').' AS taxes '.self::REFUSED_DRAFTS.'
                AND '.LeftOutTaxes::any(self::DRAFT_TAX_IDS, 'c.tax_regime_id').'
              ORDER BY c.name, q.id
              LIMIT :limit OFFSET :offset',
            $this->refusedBindings($company) + ['limit' => $request->size, 'offset' => $request->offset()],
        );

        return new Page(\array_map(static fn (array $row): WatchItem => new WatchItem(self::REGIME_REFUSES_TAX, Rows::text($row['id']), [
            'customer' => Rows::text($row['name']),
            'taxes' => Rows::text($row['taxes']),
        ]), $rows), $total, $request);
    }

    /** @return array<string, string> */
    private function refusedBindings(Company $company): array
    {
        return ['company' => $company->getId()->toRfc4122(), 'draft' => QuoteStatus::Draft->value, ...$this->leftOut->parameters($company)];
    }

    /** @return array<string, string> */
    private function bindings(Company $company, \DateTimeImmutable $today): array
    {
        $days = $this->settings->value(new SettingContext($company), QuoteSettings::WATCH_ENDING_DAYS);
        if (!\is_int($days)) {
            throw new \LogicException(\sprintf('%s is not an integer.', QuoteSettings::WATCH_ENDING_DAYS));
        }

        return [
            'company' => $company->getId()->toRfc4122(),
            'sent' => QuoteStatus::Sent->value,
            'until' => $today->modify('+'.($days - 1).' days')->format('Y-m-d'),
        ];
    }

    private static function known(string $kind): void
    {
        if (self::TO_FOLLOW_UP !== $kind && self::REGIME_REFUSES_TAX !== $kind) {
            throw new \LogicException(\sprintf('The quotes watch has no %s.', $kind));
        }
    }
}
