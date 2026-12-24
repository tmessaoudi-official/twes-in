<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Infrastructure\Doctrine;

use App\Module\Customers\Domain\Model\Customer;
use App\Module\Quotes\Domain\Model\Quote;
use App\Module\Quotes\Domain\Model\QuoteLine;
use App\Module\Quotes\Domain\Repository\QuoteRepository;
use App\Module\Quotes\Domain\ValueObject\QuoteSearch;
use App\Module\Quotes\Domain\ValueObject\QuoteStatus;
use App\Shared\Domain\Service\TypedText;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Shared\Infrastructure\Doctrine\Intervals;
use App\Shared\Infrastructure\Doctrine\KeptRecords;
use App\Shared\Infrastructure\Doctrine\ListOrder;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Shared\Infrastructure\Doctrine\SearchText;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineQuoteRepository implements QuoteRepository
{
    /** The condition the quote trigram index answers; `SearchIndexesTest` proves the pair. */
    public const string MATCHES_WORDS = "SEARCH_TEXT(q.number, q.customerReference, JSON_VALUES(q.customerSnapshot), q.receivedByName) LIKE CONCAT('%', SEARCH_TEXT(:text), '%')";
    /**
     * The words, or the customers the list shows by them: an OR on the document's own columns, each half answered by its
     * own index (idx_quote_search, idx_quote_customer), as `SearchIndexesTest` holds.
     */
    public const string MATCHES_WORDS_OR_CUSTOMERS = '('.self::MATCHES_WORDS.' OR q.customer IN (:customersNamed))';

    private const string EXPIRED = 'expired';
    private const string INVOICED = 'invoiced';

    private const array SORTED_BY = [
        'number' => 'q.number',
        'customer' => 'CASE WHEN ck.id IS NULL THEN c.name ELSE ck.name END',
        'issueDate' => 'q.issueDate',
        'validUntil' => 'q.validUntil',
        'status' => 'q.status',
    ];

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function search(Uuid $companyId, QuoteSearch $search, PageRequest $page): Page
    {
        $query = $this->filtered($companyId, $search)->select('q', 'c');
        // A draft has no number and no issue day, so neither can settle a tie: the newest first, and the id last,
        // which is unique and never empty.
        ListOrder::apply($query, $search->order, self::SORTED_BY, ['number', 'issueDate', 'validUntil'], 'q.createdAt', \SortDirection::Descending, numbers: ['number'])
            ->addOrderBy('q.id', \SortDirection::Descending)
            ->setFirstResult($page->offset())->setMaxResults($page->size);

        $paginator = new Paginator($query, fetchJoinCollection: false)->setUseOutputWalkers(false);
        /** @var list<Quote> $quotes */
        $quotes = iterator_to_array($paginator, false);
        $this->loadWhatARowShows($quotes);

        return new Page($quotes, \count($paginator), $page);
    }

    /**
     * A row answers its lines with their taxes, units and products, read in one statement for the whole page: they
     * cost the same for 1 row or 100. The query only fills collections of quotes already in memory.
     *
     * @param list<Quote> $quotes
     */
    private function loadWhatARowShows(array $quotes): void
    {
        if ([] === $quotes) {
            return;
        }
        $this->entityManager
            ->createQuery('SELECT q, l, lt, u, p FROM '.Quote::class.' q LEFT JOIN q.lines l LEFT JOIN l.taxes lt LEFT JOIN l.unit u LEFT JOIN l.product p WHERE q.id IN (:ids)')
            ->setParameter('ids', array_map(static fn (Quote $quote): string => $quote->getId()->toRfc4122(), $quotes), ArrayParameterType::STRING)
            ->getResult();
    }

    public function statusCounts(Uuid $companyId, QuoteSearch $search): array
    {
        // The chips narrow by status themselves, so whatever status the search carried is left aside.
        $counts = array_fill_keys(array_map(static fn (QuoteStatus $status): string => $status->value, QuoteStatus::cases()), 0);
        /** @var list<array{status: QuoteStatus, total: int|string}> $rows the column is mapped to the enum */
        $rows = $this->filtered($companyId, $search->withoutStatus())
            ->select('q.status AS status', 'COUNT(q.id) AS total')->groupBy('q.status')
            ->getQuery()->getArrayResult();
        foreach ($rows as $row) {
            $counts[$row['status']->value] = (int) $row['total'];
        }
        $all = array_sum($counts);
        // By the very conditions the list narrows with, so each chip and the list it opens cannot disagree.
        foreach ([self::EXPIRED => $search->onlyExpired(), self::INVOICED => $search->onlyInvoiced()] as $shown => $only) {
            $counts[$shown] = (int) $this->filtered($companyId, $only)->select('COUNT(q.id)')->getQuery()->getSingleScalarResult();
        }

        return ['all' => $all, 'statuses' => $counts];
    }

    public function invoiceIds(Uuid $companyId): array
    {
        // A single column is handed back as the database gives it, its type never converted: the id's text.
        $ids = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT q.invoiceId')->from(Quote::class, 'q')
            ->where('q.company = :company')->setParameter('company', $companyId, 'uuid')
            ->andWhere('q.status = :accepted')->setParameter('accepted', QuoteStatus::Accepted->value)
            ->andWhere('q.invoiceId IS NOT NULL')
            ->getQuery()->getSingleColumnResult();

        return array_values(array_map(static fn (mixed $id): Uuid => Uuid::fromString(Rows::text($id)), $ids));
    }

    /** The company's quotes narrowed as a search asks, its order and its page left to the caller. */
    private function filtered(Uuid $companyId, QuoteSearch $search): QueryBuilder
    {
        $query = $this->entityManager->createQueryBuilder()
            ->from(Quote::class, 'q')
            ->join('q.customer', 'c')
            ->leftJoin('c.mergedInto', 'ck')
            ->where('q.company = :company')->setParameter('company', $companyId, 'uuid');
        $words = TypedText::trimmed($search->text ?? '');
        if (mb_strlen($words) >= SearchText::SHORTEST && [] !== $search->customersNamed) {
            $query->andWhere(self::MATCHES_WORDS_OR_CUSTOMERS)->setParameter('text', SearchText::escapeLike($words))
                ->setParameter('customersNamed', array_map(static fn (Uuid $each): string => $each->toRfc4122(), $search->customersNamed), ArrayParameterType::STRING);
        } elseif (mb_strlen($words) >= SearchText::SHORTEST) {
            $query->andWhere(self::MATCHES_WORDS)->setParameter('text', SearchText::escapeLike($words));
        } elseif ('' !== $words) {
            $query->andWhere('LOWER(q.number) = LOWER(:number)')->setParameter('number', $words);
        }
        // The values of one filter are OR'd, the filters AND'd. Expired and invoiced are two more values of the status filter.
        $status = [];
        if ([] !== $search->statuses) {
            $status[] = 'q.status IN (:statuses)';
            $query->setParameter('statuses', array_map(static fn (QuoteStatus $each): string => $each->value, $search->statuses), ArrayParameterType::STRING);
        }
        if ($search->expired) {
            // As `Quote::isExpired` reads it.
            $status[] = '(q.status = :sent AND q.validUntil < :today)';
            $query->setParameter('sent', QuoteStatus::Sent->value)
                ->setParameter('today', $search->today ?? throw new \LogicException('What expired is asked with the day it is read on.'), Types::DATE_IMMUTABLE);
        }
        if ($search->invoiced) {
            $status[] = '(q.status = :accepted AND q.invoiceId IS NOT NULL'.([] === $search->invoicesGone ? '' : ' AND q.invoiceId NOT IN (:invoicesGone)').')';
            $query->setParameter('accepted', QuoteStatus::Accepted->value);
            if ([] !== $search->invoicesGone) {
                $query->setParameter('invoicesGone', array_map(static fn (Uuid $each): string => $each->toRfc4122(), $search->invoicesGone), ArrayParameterType::STRING);
            }
        }
        if ([] !== $status) {
            $query->andWhere('('.implode(' OR ', $status).')');
        }
        if ([] !== $search->customers) {
            // A customer's documents are also those made out to a customer merged into it.
            $query->andWhere(KeptRecords::askedDql('c', Customer::class, ':customerIds'))
                ->setParameter('customerIds', array_map(static fn (Uuid $each): string => $each->toRfc4122(), $search->customers), ArrayParameterType::STRING);
        }
        Intervals::days($query, 'q.issueDate', 'issued', $search->issueDate);

        return $query;
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?Quote
    {
        $quote = $this->entityManager->find(Quote::class, $id);

        return null !== $quote && $quote->getCompany()->getId()->equals($companyId) ? $quote : null;
    }

    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?Quote
    {
        $quote = $this->entityManager->createQueryBuilder()
            ->select('q')
            ->from(Quote::class, 'q')
            ->where('q.id = :id')
            ->andWhere('q.company = :company')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('company', $companyId, 'uuid')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $quote instanceof Quote ? $quote : null;
    }

    public function numberTaken(Uuid $companyId, string $number): bool
    {
        return null !== $this->entityManager->getRepository(Quote::class)->findOneBy(['company' => $companyId, 'number' => $number]);
    }

    public function ofLineIdsInCompany(array $lineIds, Uuid $companyId, bool $locked): array
    {
        if ([] === $lineIds) {
            return [];
        }
        $query = $this->entityManager->createQueryBuilder()
            ->select('q')
            ->from(Quote::class, 'q')
            ->where('q.id IN (SELECT IDENTITY(l.quote) FROM '.QuoteLine::class.' l WHERE l.id IN (:ids))')
            ->andWhere('q.company = :company')
            ->orderBy('q.id')
            ->setParameter('ids', array_map(static fn (Uuid $id): string => $id->toRfc4122(), $lineIds), ArrayParameterType::STRING)
            ->setParameter('company', $companyId, 'uuid')
            ->getQuery();
        if ($locked) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true);
        }
        $quotes = Rows::entities($query->getResult(), Quote::class);
        $this->loadWhatARowShows($quotes);

        return $quotes;
    }

    public function save(Quote $quote): void
    {
        $this->entityManager->persist($quote);
        $this->entityManager->flush();
    }
}
