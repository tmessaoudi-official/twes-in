<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Purchases\Infrastructure\Doctrine;

use App\Module\Purchases\Domain\Model\PurchaseOrder;
use App\Module\Purchases\Domain\Repository\PurchaseOrderRepository;
use App\Module\Purchases\Domain\ValueObject\PurchaseOrderSearch;
use App\Module\Purchases\Domain\ValueObject\PurchaseOrderStatus;
use App\Shared\Domain\Service\TypedText;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Shared\Infrastructure\Doctrine\Intervals;
use App\Shared\Infrastructure\Doctrine\ListOrder;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Shared\Infrastructure\Doctrine\SearchText;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrinePurchaseOrderRepository implements PurchaseOrderRepository
{
    /**
     * The condition the purchase order trigram index answers, an order found by its number, its vendor or who received
     * its goods; `SearchIndexesTest` proves the pair.
     */
    public const string MATCHES_WORDS = "SEARCH_TEXT(o.number, o.vendorName, o.receivers) LIKE CONCAT('%', SEARCH_TEXT(:text), '%')";
    /**
     * The words, or the vendors the list shows by them: an OR on the order's own columns, each half answered by its own
     * index (idx_purchase_order_search, idx_purchase_order_vendor), as `SearchIndexesTest` holds.
     */
    public const string MATCHES_WORDS_OR_VENDORS = '('.self::MATCHES_WORDS.' OR o.vendorId IN (:vendorsNamed))';

    private const string LATE = 'late';

    private const array SORTED_BY = [
        'number' => 'o.number',
        'vendor' => 'o.vendorName',
        'issueDate' => 'o.issueDate',
        'expectedOn' => 'o.expectedOn',
        'status' => 'o.status',
    ];

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function search(Uuid $companyId, PurchaseOrderSearch $search, PageRequest $page): Page
    {
        $query = $this->filtered($companyId, $search)->select('o');
        // A draft has no number and no issue day, so neither can settle a tie: the newest first, and the id last.
        ListOrder::apply($query, $search->order, $this->sortedBy($query, $search), ['number', 'issueDate', 'expectedOn'], 'o.createdAt', \SortDirection::Descending, numbers: ['number'])
            ->addOrderBy('o.id', \SortDirection::Descending)
            ->setFirstResult($page->offset())->setMaxResults($page->size);

        $paginator = new Paginator($query, fetchJoinCollection: false)->setUseOutputWalkers(false);
        /** @var list<PurchaseOrder> $orders */
        $orders = iterator_to_array($paginator, false);
        $this->loadWhatARowShows($orders);

        return new Page($orders, \count($paginator), $page);
    }

    /**
     * What each sort reads: a vendor by the name the screens give it when the search carries those names, each order's
     * saved one otherwise, which is also what a vendor the names leave out falls back to.
     *
     * @return array<string, string>
     */
    private function sortedBy(QueryBuilder $query, PurchaseOrderSearch $search): array
    {
        if ([] === $search->vendorNames || !$search->sortsByVendor()) {
            return self::SORTED_BY;
        }
        $when = [];
        $index = 0;
        foreach ($search->vendorNames as $id => $name) {
            $when[] = "WHEN o.vendorId = :shown_vendor_$index THEN :shown_name_$index";
            $query->setParameter("shown_vendor_$index", $id, 'uuid')->setParameter("shown_name_$index", $name);
            ++$index;
        }
        $query->addSelect('CASE '.implode(' ', $when).' ELSE o.vendorName END AS HIDDEN vendor_shown');

        return ['vendor' => 'vendor_shown'] + self::SORTED_BY;
    }

    public function vendorIds(Uuid $companyId): array
    {
        // A single column is handed back as the database gives it, its type never converted: the id's text.
        $ids = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT o.vendorId')->from(PurchaseOrder::class, 'o')
            ->where('o.company = :company')->setParameter('company', $companyId, 'uuid')
            ->getQuery()->getSingleColumnResult();

        return array_values(array_map(static fn (mixed $id): Uuid => Uuid::fromString(Rows::text($id)), $ids));
    }

    /**
     * A row answers its lines with their units, read in one statement for the whole page rather than row by row.
     *
     * @param list<PurchaseOrder> $orders
     */
    private function loadWhatARowShows(array $orders): void
    {
        if ([] === $orders) {
            return;
        }
        $this->entityManager
            ->createQuery('SELECT o, l, u FROM '.PurchaseOrder::class.' o LEFT JOIN o.lines l LEFT JOIN l.unit u WHERE o.id IN (:ids)')
            ->setParameter('ids', array_map(static fn (PurchaseOrder $order): string => $order->getId()->toRfc4122(), $orders), ArrayParameterType::STRING)
            ->getResult();
    }

    public function statusCounts(Uuid $companyId, PurchaseOrderSearch $search): array
    {
        // The chips narrow by status themselves, so whatever status the search carried is left aside.
        $counts = array_fill_keys(array_map(static fn (PurchaseOrderStatus $status): string => $status->value, PurchaseOrderStatus::cases()), 0);
        /** @var list<array{status: PurchaseOrderStatus, total: int|string}> $rows the column is mapped to the enum */
        $rows = $this->filtered($companyId, $search->withoutStatus())
            ->select('o.status AS status', 'COUNT(o.id) AS total')->groupBy('o.status')
            ->getQuery()->getArrayResult();
        foreach ($rows as $row) {
            $counts[$row['status']->value] = (int) $row['total'];
        }
        $all = array_sum($counts);
        // Late by the very condition the list narrows with, so the chip and the list it opens cannot disagree.
        $counts[self::LATE] = (int) $this->filtered($companyId, $search->onlyLate())
            ->select('COUNT(o.id)')->getQuery()->getSingleScalarResult();

        return ['all' => $all, 'statuses' => $counts];
    }

    /** The company's orders narrowed as a search asks, its order and its page left to the caller. */
    private function filtered(Uuid $companyId, PurchaseOrderSearch $search): QueryBuilder
    {
        $query = $this->entityManager->createQueryBuilder()
            ->from(PurchaseOrder::class, 'o')
            ->where('o.company = :company')->setParameter('company', $companyId, 'uuid');
        $words = TypedText::trimmed($search->text ?? '');
        if (mb_strlen($words) >= SearchText::SHORTEST && [] !== $search->vendorsNamed) {
            $query->andWhere(self::MATCHES_WORDS_OR_VENDORS)->setParameter('text', SearchText::escapeLike($words))
                ->setParameter('vendorsNamed', array_map(static fn (Uuid $each): string => $each->toRfc4122(), $search->vendorsNamed), ArrayParameterType::STRING);
        } elseif (mb_strlen($words) >= SearchText::SHORTEST) {
            $query->andWhere(self::MATCHES_WORDS)->setParameter('text', SearchText::escapeLike($words));
        } elseif ('' !== $words) {
            $query->andWhere('LOWER(o.number) = LOWER(:number)')->setParameter('number', $words);
        }
        // The values of one filter are OR'd, the filters AND'd. Late is one more value of the status filter.
        $status = [];
        if ([] !== $search->statuses) {
            $status[] = 'o.status IN (:statuses)';
            $query->setParameter('statuses', self::values($search->statuses), ArrayParameterType::STRING);
        }
        if ($search->late) {
            $status[] = '(o.status IN (:awaited) AND o.expectedOn < :lateBefore)';
            $query->setParameter('awaited', self::values(array_filter(PurchaseOrderStatus::cases(), static fn (PurchaseOrderStatus $each): bool => $each->open())), ArrayParameterType::STRING)
                ->setParameter('lateBefore', $search->lateBefore ?? throw new \LogicException('What is late is asked with the day it is late before.'));
        }
        if ([] !== $status) {
            $query->andWhere('('.implode(' OR ', $status).')');
        }
        if ([] !== $search->vendors) {
            $query->andWhere('o.vendorId IN (:vendorIds)')
                ->setParameter('vendorIds', array_map(static fn (Uuid $each): string => $each->toRfc4122(), $search->vendors), ArrayParameterType::STRING);
        }
        Intervals::days($query, 'o.issueDate', 'issued', $search->issueDate);
        Intervals::days($query, 'o.expectedOn', 'expected', $search->expectedOn);

        return $query;
    }

    /**
     * @param array<PurchaseOrderStatus> $statuses
     *
     * @return list<string>
     */
    private static function values(array $statuses): array
    {
        return array_values(array_map(static fn (PurchaseOrderStatus $each): string => $each->value, $statuses));
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?PurchaseOrder
    {
        $order = $this->entityManager->find(PurchaseOrder::class, $id);

        return null !== $order && $order->getCompany()->getId()->equals($companyId) ? $order : null;
    }

    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?PurchaseOrder
    {
        $order = $this->entityManager->createQueryBuilder()
            ->select('o')
            ->from(PurchaseOrder::class, 'o')
            ->where('o.id = :id')
            ->andWhere('o.company = :company')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('company', $companyId, 'uuid')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $order instanceof PurchaseOrder ? $order : null;
    }

    public function namingMember(Uuid $memberId): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            <<<'SQL'
                SELECT DISTINCT r.purchase_order_id::text AS id, r.company_id::text AS company_id FROM goods_receipt r
                WHERE (r.received_by_member_id = :member AND r.received_by_name IS NOT NULL)
                   OR jsonb_path_exists(r.receiver_corrections, '$[*] ? (@.previousContactId == $member && @.previous != null)', jsonb_build_object('member', CAST(:member AS text)))
                ORDER BY 1
                SQL,
            ['member' => $memberId->toRfc4122()],
        );

        return array_map(static fn (array $row): array => ['id' => Uuid::fromString(Rows::text($row['id'])), 'companyId' => Uuid::fromString(Rows::text($row['company_id']))], $rows);
    }

    public function numberTaken(Uuid $companyId, string $number): bool
    {
        return null !== $this->entityManager->getRepository(PurchaseOrder::class)->findOneBy(['company' => $companyId, 'number' => $number]);
    }

    public function save(PurchaseOrder $order): void
    {
        $this->entityManager->persist($order);
        $this->entityManager->flush();
    }
}
