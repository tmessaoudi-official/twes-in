<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Expenses\Infrastructure\Doctrine;

use App\Module\Expenses\Domain\Model\Expense;
use App\Module\Expenses\Domain\Repository\ExpenseRepository;
use App\Module\Expenses\Domain\ValueObject\ExpenseSearch;
use App\Module\Expenses\Domain\ValueObject\ExpenseStatus;
use App\Module\Vendors\Domain\Model\Vendor;
use App\Shared\Domain\Service\TypedText;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Shared\Domain\ValueObject\PaymentMethod;
use App\Shared\Infrastructure\Doctrine\Intervals;
use App\Shared\Infrastructure\Doctrine\KeptRecords;
use App\Shared\Infrastructure\Doctrine\ListOrder;
use App\Shared\Infrastructure\Doctrine\SearchText;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineExpenseRepository implements ExpenseRepository
{
    /** The condition the expense trigram index answers; `SearchIndexesTest` proves the pair. */
    public const string MATCHES_WORDS = "SEARCH_TEXT(e.description, e.reference) LIKE CONCAT('%', SEARCH_TEXT(:text), '%')";
    private const string LATE = 'late';

    private const array SORTED_BY = [
        'date' => 'e.date',
        'description' => 'e.description',
        // Who was paid, as the list's column reads it: the vendor, the one kept for a vendor merged away, else the
        // payee written on the expense.
        'vendor' => ['CASE WHEN v.id IS NULL THEN e.payee ELSE COALESCE(vk.name, v.name) END', 'COALESCE(v.name, e.payee) IS NULL'],
        'category' => 'k.name',
        'amountGross' => 'e.amountGross',
        'status' => 'e.status',
    ];

    /** The same sorts where the company's screens name the vendor recorded rather than the one kept. */
    private const array SORTED_BY_RECORDED = [
        ...self::SORTED_BY,
        'vendor' => ['CASE WHEN v.id IS NULL THEN e.payee ELSE v.name END', 'COALESCE(v.name, e.payee) IS NULL'],
    ];

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function paidBetween(Uuid $companyId, \DateTimeImmutable $from, \DateTimeImmutable $until): array
    {
        /** @var list<Expense> $expenses */
        $expenses = $this->entityManager->createQueryBuilder()
            ->select('e', 'v')->from(Expense::class, 'e')
            ->leftJoin('e.vendor', 'v')
            ->where('e.company = :company')->setParameter('company', $companyId, 'uuid')
            ->andWhere('e.status = :paid')->setParameter('paid', ExpenseStatus::Paid)
            ->andWhere('e.paidOn >= :from')->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->andWhere('e.paidOn < :until')->setParameter('until', $until, Types::DATE_IMMUTABLE)
            ->orderBy('e.paidOn', \SortDirection::Ascending)->addOrderBy('e.createdAt', \SortDirection::Ascending)->addOrderBy('e.id', \SortDirection::Ascending)
            ->getQuery()->getResult();

        return $expenses;
    }

    public function recordedGrossBetween(Uuid $companyId, \DateTimeImmutable $from, \DateTimeImmutable $until): string
    {
        $sum = $this->entityManager->createQueryBuilder()
            ->select('COALESCE(SUM(e.amountGross), 0)')->from(Expense::class, 'e')
            ->where('e.company = :company')->setParameter('company', $companyId, 'uuid')
            ->andWhere('e.status IN (:recorded)')->setParameter('recorded', [ExpenseStatus::Recorded, ExpenseStatus::Paid])
            ->andWhere('e.date >= :from')->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->andWhere('e.date < :until')->setParameter('until', $until, Types::DATE_IMMUTABLE)
            ->getQuery()->getSingleScalarResult();
        \assert(is_numeric($sum));

        return (string) $sum;
    }

    public function search(Uuid $companyId, ExpenseSearch $search, PageRequest $page): Page
    {
        $query = $this->filtered($companyId, $search)->select('e', 'v', 'vk', 'k');
        // Asked for nothing, the list reads the latest day first, as it always has; the day is a sort key of its own,
        // so it is the default rather than the tie-break, which would name the same column twice. An expense carries
        // no number, so what settles a tie is when it was filed, then its id, which is unique and never empty.
        $order = [] === $search->order ? ['date' => 'desc'] : $search->order;
        ListOrder::apply($query, $order, $search->vendorAsRecorded ? self::SORTED_BY_RECORDED : self::SORTED_BY, ['vendor', 'category'], 'e.createdAt', \SortDirection::Descending)
            ->addOrderBy('e.id', \SortDirection::Descending)
            ->setFirstResult($page->offset())->setMaxResults($page->size);

        $paginator = new Paginator($query, fetchJoinCollection: false)->setUseOutputWalkers(false);
        /** @var list<Expense> $expenses */
        $expenses = iterator_to_array($paginator, false);
        $this->loadWhatARowShows($expenses);

        return new Page($expenses, \count($paginator), $page);
    }

    /**
     * A row answers its bill: the lines with their rates, and the taxes. Read for the whole page at once, they cost the
     * same for 1 row or 100 (Doctrine, "Improving performance": fetch joins). Two statements rather than one join of
     * both collections, whose rows would multiply each other. The queries only fill collections of expenses in memory.
     *
     * @param list<Expense> $expenses
     */
    private function loadWhatARowShows(array $expenses): void
    {
        if ([] === $expenses) {
            return;
        }
        $ids = array_map(static fn (Expense $expense): string => $expense->getId()->toRfc4122(), $expenses);
        $this->entityManager
            ->createQuery('SELECT e, l, lt FROM '.Expense::class.' e LEFT JOIN e.lines l LEFT JOIN l.taxes lt WHERE e.id IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::STRING)
            ->getResult();
        $this->entityManager
            ->createQuery('SELECT e, x FROM '.Expense::class.' e LEFT JOIN e.taxes x WHERE e.id IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::STRING)
            ->getResult();
    }

    public function statusCounts(Uuid $companyId, ExpenseSearch $search): array
    {
        // The chips narrow by status themselves, so whatever status the search carried is left aside.
        $statusFree = $search->withoutStatus();
        $counts = array_fill_keys(array_map(static fn (ExpenseStatus $status): string => $status->value, ExpenseStatus::cases()), 0);
        /** @var list<array{status: ExpenseStatus, total: int|string}> $rows the column is mapped to the enum */
        $rows = $this->filtered($companyId, $statusFree)
            ->select('e.status AS status', 'COUNT(e.id) AS total')->groupBy('e.status')
            ->getQuery()->getArrayResult();
        foreach ($rows as $row) {
            $counts[$row['status']->value] = (int) $row['total'];
        }
        $all = array_sum($counts);
        // Late by the very condition the list narrows with, so the chip and the list it opens cannot disagree.
        $counts[self::LATE] = (int) $this->filtered($companyId, $search->onlyLate())
            ->select('COUNT(e.id)')->getQuery()->getSingleScalarResult();

        return ['all' => $all, 'statuses' => $counts];
    }

    /** The company's expenses narrowed as a search asks, its order and its page left to the caller. */
    private function filtered(Uuid $companyId, ExpenseSearch $search): QueryBuilder
    {
        // The vendor and the category are optional, so a left join: narrowing by one is what excludes the rows
        // without it, never the join itself.
        $query = $this->entityManager->createQueryBuilder()
            ->from(Expense::class, 'e')
            ->leftJoin('e.vendor', 'v')->leftJoin('v.mergedInto', 'vk')->leftJoin('e.category', 'k')
            ->where('e.company = :company')->setParameter('company', $companyId, 'uuid');
        $words = TypedText::trimmed($search->text ?? '');
        if (mb_strlen($words) >= SearchText::SHORTEST) {
            $query->andWhere(self::MATCHES_WORDS)->setParameter('text', SearchText::escapeLike($words));
        } elseif ('' !== $words) {
            $query->andWhere('LOWER(e.reference) = LOWER(:reference)')->setParameter('reference', $words);
        }
        // The values of one filter are OR'd, the filters AND'd. Late is one more value of the status filter.
        $status = [];
        if ([] !== $search->statuses) {
            $status[] = 'e.status IN (:statuses)';
            $query->setParameter('statuses', array_map(static fn (ExpenseStatus $each): string => $each->value, $search->statuses), ArrayParameterType::STRING);
        }
        if ($search->late) {
            // The due day as `Expense::getDueDate` counts it: the recorded vendor's terms from the expense's day.
            $status[] = "(e.status = :toPay AND DATE_ADD(e.date, v.paymentTermsDays, 'DAY') < :lateBefore)";
            $query->setParameter('toPay', ExpenseStatus::Recorded->value)
                ->setParameter('lateBefore', $search->lateBefore ?? throw new \LogicException('What is late is asked with the day it is late before.'));
        }
        if ([] !== $status) {
            $query->andWhere('('.implode(' OR ', $status).')');
        }
        if ([] !== $search->vendors) {
            // A vendor's expenses are also those recorded with a vendor merged into it.
            $query->andWhere(KeptRecords::askedDql('v', Vendor::class, ':vendorIds'))->setParameter('vendorIds', self::ids($search->vendors), ArrayParameterType::STRING);
        }
        if ([] !== $search->categories) {
            $query->andWhere('e.category IN (:categoryIds)')->setParameter('categoryIds', self::ids($search->categories), ArrayParameterType::STRING);
        }
        if ([] !== $search->paymentMethods) {
            $query->andWhere('e.paymentMethod IN (:paymentMethods)')
                ->setParameter('paymentMethods', array_map(static fn (PaymentMethod $each): string => $each->value, $search->paymentMethods), ArrayParameterType::STRING);
        }
        if (null !== $search->withheld) {
            $query->andWhere($search->withheld ? 'e.withholdingAmount IS NOT NULL' : 'e.withholdingAmount IS NULL');
        }
        Intervals::days($query, 'e.date', 'date', $search->date);
        Intervals::amounts($query, 'e.amountGross', 'gross', $search->amountGross);

        return $query;
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<string>
     */
    private static function ids(array $ids): array
    {
        return array_map(static fn (Uuid $each): string => $each->toRfc4122(), $ids);
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?Expense
    {
        $expense = $this->entityManager->find(Expense::class, $id);

        return null !== $expense && $expense->getCompany()->getId()->equals($companyId) ? $expense : null;
    }

    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?Expense
    {
        $expense = $this->entityManager->createQueryBuilder()
            ->select('e')->from(Expense::class, 'e')
            ->where('e.id = :id')->setParameter('id', $id, 'uuid')
            ->andWhere('e.company = :company')->setParameter('company', $companyId, 'uuid')
            ->getQuery()
            // SELECT … FOR UPDATE, which Doctrine refuses outside a transaction; the refresh hint replaces whatever an
            // earlier read of the row in this request left in memory with what the lock just read.
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $expense instanceof Expense ? $expense : null;
    }

    public function save(Expense $expense): void
    {
        $this->entityManager->persist($expense);
        $this->entityManager->flush();
    }
}
