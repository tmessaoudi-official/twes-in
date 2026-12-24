<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Doctrine;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Model\InvoiceLine;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Module\Invoices\Domain\ValueObject\InvoiceKind;
use App\Module\Invoices\Domain\ValueObject\InvoiceSearch;
use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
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
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineInvoiceRepository implements InvoiceRepository
{
    /**
     * The words of `:text`, found through idx_invoice_search: the index is built on this very SEARCH_TEXT expression.
     * All of it is the invoice's own, because an index cannot span a join — and a condition OR-ed onto the customer
     * table would leave this half indexed and scan the other, which no assertion here would notice.
     */
    public const string MATCHES_WORDS = "SEARCH_TEXT(i.number, i.customerReference, JSON_VALUES(i.customerSnapshot), i.receivedByName) LIKE CONCAT('%', SEARCH_TEXT(:text), '%')";
    /**
     * The words, or the customers the list shows by them: an OR on the document's own columns, each half answered by its
     * own index (idx_invoice_search, idx_invoice_customer), as `SearchIndexesTest` holds.
     */
    public const string MATCHES_WORDS_OR_CUSTOMERS = '('.self::MATCHES_WORDS.' OR i.customer IN (:customersNamed))';
    private const string OVERDUE = 'overdue';
    /** How many ids one statement names: a statement takes 65,535 parameters at most. */
    private const int IDS_PER_READ = 1000;
    private const array SORTED_BY = ['number' => 'i.number', 'customer' => 'CASE WHEN ck.id IS NULL THEN c.name ELSE ck.name END', 'issueDate' => 'i.issueDate', 'dueDate' => 'i.dueDate', 'status' => 'i.status'];

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function ofCompany(Uuid $companyId): array
    {
        return $this->entityManager->getRepository(Invoice::class)->findBy(['company' => $companyId], ['createdAt' => 'DESC', 'id' => 'DESC']);
    }

    public function search(Uuid $companyId, InvoiceSearch $search, PageRequest $page): Page
    {
        $query = $this->filtered($companyId, $search)->select('i', 'c');
        // A draft has no number, so the number cannot settle a tie the way a product's reference does: the newest
        // first, and the id last, which is unique and never null.
        ListOrder::apply($query, $search->order, self::SORTED_BY, ['number', 'issueDate', 'dueDate'], 'i.createdAt', \SortDirection::Descending, numbers: ['number'])
            ->addOrderBy('i.id', \SortDirection::Descending)
            ->setFirstResult($page->offset())->setMaxResults($page->size);

        // Nothing is fetch-joined, so the count is COUNT(i.id): the default output walker counts a SELECT DISTINCT of every
        // column of the row and its customer, 8.4 s at a million invoices.
        $paginator = new Paginator($query, fetchJoinCollection: false)->setUseOutputWalkers(false);
        /** @var list<Invoice> $invoices */
        $invoices = iterator_to_array($paginator, false);
        $this->loadWhatARowShows($invoices);

        return new Page($invoices, \count($paginator), $page);
    }

    public function statusCounts(Uuid $companyId, InvoiceSearch $search, \DateTimeImmutable $today): array
    {
        // The chips narrow by status themselves, so whatever statuses the search carried are left aside.
        $statusFree = $search->withoutStatus();
        $statuses = array_map(static fn (InvoiceStatus $status): string => $status->value, InvoiceStatus::cases());
        $counts = array_fill_keys($statuses, 0);
        /** @var list<array{status: InvoiceStatus, n: int|string}> $rows the column is mapped to the enum */
        $rows = $this->filtered($companyId, $statusFree)
            ->select('i.status AS status', 'COUNT(i.id) AS n')->groupBy('i.status')
            ->getQuery()->getArrayResult();
        foreach ($rows as $row) {
            $counts[$row['status']->value] = (int) $row['n'];
        }
        $all = array_sum($counts);
        // Overdue by the very condition the list narrows with, so the chip and the list it opens cannot disagree.
        $counts[self::OVERDUE] = (int) $this->filtered($companyId, $search->onlyOverdue($today))
            ->select('COUNT(i.id)')->getQuery()->getSingleScalarResult();

        return ['all' => $all, 'statuses' => $counts];
    }

    public function overdueOf(Uuid $companyId, Uuid $customerId, \DateTimeImmutable $today): array
    {
        // The chip's own search narrowed to the customer, so the account and the list it would open cannot disagree.
        $row = $this->filtered($companyId, new InvoiceSearch(customers: [$customerId])->onlyOverdue($today))
            ->select('COALESCE(SUM(i.amountDue), 0) AS amount', 'COUNT(i.id) AS n', 'MIN(i.dueDate) AS oldest')
            ->getQuery()->getSingleResult();
        if (!\is_array($row)) {
            throw new \UnexpectedValueException('An overdue sum came back as no row.');
        }
        $amount = $row['amount'] ?? null;
        $count = $row['n'] ?? null;
        $oldest = $row['oldest'] ?? null;
        if (!is_numeric($amount) || !is_numeric($count) || (null !== $oldest && !\is_string($oldest))) {
            throw new \UnexpectedValueException('An overdue sum came back in a shape it is never written in.');
        }

        return ['amount' => (string) $amount, 'count' => (int) $count, 'oldestDueDate' => null === $oldest ? null : new \DateTimeImmutable($oldest)];
    }

    public function overdueRows(Uuid $companyId, \DateTimeImmutable $today): array
    {
        $rows = $this->filtered($companyId, new InvoiceSearch()->onlyOverdue($today))
            ->select('i.id AS invoiceId', 'i.number AS number', 'c.id AS customerId', 'c.name AS customerName', 'ck.id AS keptId', 'ck.name AS keptName', 'i.dueDate AS dueDate', 'i.amountDue AS amountDue')
            ->addSelect('LENGTH(i.number) AS HIDDEN numberLength')
            ->orderBy('i.dueDate')->addOrderBy('numberLength')->addOrderBy('i.number')
            ->getQuery()->getArrayResult();

        return array_values(array_map(static function (mixed $row): array {
            if (!\is_array($row) || !($row['invoiceId'] ?? null) instanceof Uuid || !($row['customerId'] ?? null) instanceof Uuid || !($row['dueDate'] ?? null) instanceof \DateTimeImmutable
                || !\is_string($row['number'] ?? null) || !\is_string($row['customerName'] ?? null) || !is_numeric($row['amountDue'] ?? null)
                || !(null === ($row['keptId'] ?? null) || $row['keptId'] instanceof Uuid) || !(null === ($row['keptName'] ?? null) || \is_string($row['keptName']))) {
                throw new \UnexpectedValueException('An overdue invoice came back in a shape it is never written in.');
            }
            // A customer merged into another is chased as the customer kept.
            [$customerId, $customerName] = $row['keptId'] instanceof Uuid && \is_string($row['keptName']) ? [$row['keptId'], $row['keptName']] : [$row['customerId'], $row['customerName']];

            return ['invoiceId' => $row['invoiceId'], 'number' => $row['number'], 'customerId' => $customerId, 'customerName' => $customerName, 'dueDate' => $row['dueDate'], 'amountDue' => (string) $row['amountDue']];
        }, $rows));
    }

    /** The company's documents narrowed as a search asks, its order and its page left to the caller. */
    private function filtered(Uuid $companyId, InvoiceSearch $search): QueryBuilder
    {
        $query = $this->entityManager->createQueryBuilder()
            ->from(Invoice::class, 'i')
            ->join('i.customer', 'c')
            ->leftJoin('c.mergedInto', 'ck')
            ->where('i.company = :company')->setParameter('company', $companyId, 'uuid');
        $words = TypedText::trimmed($search->text ?? '');
        if (mb_strlen($words) >= SearchText::SHORTEST && [] !== $search->customersNamed) {
            $query->andWhere(self::MATCHES_WORDS_OR_CUSTOMERS)->setParameter('text', SearchText::escapeLike($words))
                ->setParameter('customersNamed', array_map(static fn (Uuid $each): string => $each->toRfc4122(), $search->customersNamed), ArrayParameterType::STRING);
        } elseif (mb_strlen($words) >= SearchText::SHORTEST) {
            $query->andWhere(self::MATCHES_WORDS)->setParameter('text', SearchText::escapeLike($words));
        } elseif ('' !== $words) {
            $query->andWhere('LOWER(i.number) = LOWER(:number)')->setParameter('number', $words);
        }
        // The values of one filter are OR'd, the filters AND'd. Overdue is one more value of the status filter.
        $status = [];
        if ([] !== $search->statuses) {
            $status[] = 'i.status IN (:statuses)';
            $query->setParameter('statuses', array_map(static fn (InvoiceStatus $each): string => $each->value, $search->statuses), ArrayParameterType::STRING);
        }
        if (null !== $search->overdueOn) {
            $status[] = '(i.documentType = :overdueType AND '.InvoiceRules::OPEN_DQL.' AND i.dueDate IS NOT NULL AND i.dueDate < :overdueOn)';
            $query->setParameter('overdueType', InvoiceType::Invoice->value)
                ->setParameter('open', InvoiceRules::OPEN_STATUSES, ArrayParameterType::STRING)
                ->setParameter('overdueOn', $search->overdueOn);
        }
        if ([] !== $status) {
            $query->andWhere('('.implode(' OR ', $status).')');
        }
        if ([] !== $search->documentTypes) {
            $kinds = array_map(static fn (InvoiceKind $kind): string => match ($kind) {
                InvoiceKind::Invoice => '(i.documentType = :kindInvoice AND i.deposit = false)',
                InvoiceKind::Deposit => '(i.documentType = :kindInvoice AND i.deposit = true)',
                InvoiceKind::CreditNote => 'i.documentType = :kindCreditNote',
            }, $search->documentTypes);
            $query->andWhere('('.implode(' OR ', array_unique($kinds)).')');
            if ([] !== array_filter($search->documentTypes, static fn (InvoiceKind $kind): bool => InvoiceKind::CreditNote !== $kind)) {
                $query->setParameter('kindInvoice', InvoiceType::Invoice->value);
            }
            if (\in_array(InvoiceKind::CreditNote, $search->documentTypes, true)) {
                $query->setParameter('kindCreditNote', InvoiceType::CreditNote->value);
            }
        }
        if ([] !== $search->customers) {
            // A customer's documents are also those made out to a customer merged into it.
            $query->andWhere(KeptRecords::askedDql('c', Customer::class, ':customerIds'))
                ->setParameter('customerIds', array_map(static fn (Uuid $each): string => $each->toRfc4122(), $search->customers), ArrayParameterType::STRING);
        }
        if ([] !== $search->ids) {
            $query->andWhere('i.id IN (:ids)')
                ->setParameter('ids', array_map(static fn (Uuid $each): string => $each->toRfc4122(), $search->ids), ArrayParameterType::STRING);
        }
        Intervals::days($query, 'i.issueDate', 'issued', $search->issueDate);
        Intervals::days($query, 'i.dueDate', 'due', $search->dueDate);
        Intervals::sizes($query, 'i.totalGross', 'total', $search->totalGross);
        Intervals::sizes($query, 'i.amountDue', 'owed', $search->amountDue);

        return $query;
    }

    /**
     * A row answers its lines with their taxes and products, its document taxes and its payments. Read one relation
     * at a time for every row of the page, they cost the same few statements for 1 row or 100, where walking them row
     * by row cost 183 statements for 25 (Doctrine, "Improving performance": fetch joins; audit PF-07). Each query only
     * fills collections of documents already in memory, so a page's rows come back fully loaded.
     *
     * @param list<Invoice> $invoices
     */
    private function loadWhatARowShows(array $invoices): void
    {
        if ([] === $invoices) {
            return;
        }
        $ids = array_map(static fn (Invoice $invoice): string => $invoice->getId()->toRfc4122(), $invoices);
        foreach ([
            'SELECT i, l, lt, p FROM '.Invoice::class.' i LEFT JOIN i.lines l LEFT JOIN l.taxes lt LEFT JOIN l.product p WHERE i.id IN (:ids)',
            'SELECT i, t FROM '.Invoice::class.' i LEFT JOIN i.documentTaxes t WHERE i.id IN (:ids)',
            'SELECT i, pay FROM '.Invoice::class.' i LEFT JOIN i.payments pay WHERE i.id IN (:ids)',
            // A credit note reads its invoice's lines: what it gives back, and whether goods can come back with it.
            ...(array_any($invoices, static fn (Invoice $invoice): bool => InvoiceType::CreditNote === $invoice->getType())
                ? ['SELECT i, c, cl, cp FROM '.Invoice::class.' i JOIN i.correctsInvoice c LEFT JOIN c.lines cl LEFT JOIN cl.product cp WHERE i.id IN (:ids)']
                : []),
        ] as $dql) {
            $this->entityManager->createQuery($dql)->setParameter('ids', $ids, ArrayParameterType::STRING)->getResult();
        }
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?Invoice
    {
        $invoice = $this->entityManager->find(Invoice::class, $id);

        return null !== $invoice && $invoice->getCompany()->getId()->equals($companyId) ? $invoice : null;
    }

    public function ofIdsInCompany(array $ids, Uuid $companyId): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<Invoice> $found */
        $found = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Invoice::class, 'i')
            ->where('i.company = :company')
            ->andWhere('i.id IN (:ids)')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('ids', array_map(static fn (Uuid $each): string => $each->toRfc4122(), $ids), ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        return $found;
    }

    public function withCorrectionsOfIdsInCompany(array $ids, Uuid $companyId): array
    {
        $found = $this->ofIdsInCompany($ids, $companyId);
        $this->loadWhatIsCredited($found);

        return $found;
    }

    public function uncorrectedOfIdsInCompany(array $ids, Uuid $companyId): array
    {
        $found = [];
        foreach (array_chunk($ids, self::IDS_PER_READ) as $some) {
            $rows = $this->entityManager->createQueryBuilder()
                ->select('i.id', 'i.number')->from(Invoice::class, 'i')
                ->where('i.company = :company')->setParameter('company', $companyId, 'uuid')
                ->andWhere('i.id IN (:ids)')->setParameter('ids', array_map(static fn (Uuid $each): string => $each->toRfc4122(), $some), ArrayParameterType::STRING)
                ->andWhere('i.status <> :cancelled')->setParameter('cancelled', InvoiceStatus::Cancelled->value)
                ->andWhere('NOT EXISTS (SELECT n.id FROM '.Invoice::class.' n WHERE n.correctsInvoice = i)')
                ->getQuery()->getArrayResult();
            foreach ($rows as $row) {
                $row = Rows::row($row);
                $id = $row['id'] ?? null;
                if (!$id instanceof Uuid) {
                    throw new \UnexpectedValueException('An invoice the query names came back without its id.');
                }
                $found[$id->toRfc4122()] = Rows::textOrNull($row['number'] ?? null);
            }
        }

        return $found;
    }

    public function latestOfCompany(Uuid $companyId): ?Invoice
    {
        // Walks idx_invoice_company_created backwards.
        $invoice = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Invoice::class, 'i')
            ->where('i.company = :company')
            ->andWhere('i.documentType = :invoice')
            ->andWhere('i.status <> :cancelled')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('invoice', InvoiceType::Invoice->value)
            ->setParameter('cancelled', InvoiceStatus::Cancelled->value)
            ->orderBy('i.createdAt', \SortDirection::Descending)
            ->addOrderBy('i.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $invoice instanceof Invoice ? $invoice : null;
    }

    public function numberedWithoutPdf(Uuid $companyId, int $limit): array
    {
        /** @var list<array{id: Uuid, number: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('i.id', 'i.number')
            ->from(Invoice::class, 'i')
            ->where('i.company = :company')
            ->andWhere('i.number IS NOT NULL')
            ->andWhere('i.pdfFile IS NULL')
            ->setParameter('company', $companyId, 'uuid')
            ->orderBy('i.issueDate', \SortDirection::Ascending)
            ->addOrderBy('i.id', \SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    public function lockedOfIdInCompany(Uuid $id, Uuid $companyId): ?Invoice
    {
        $invoice = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Invoice::class, 'i')
            ->where('i.id = :id')
            ->andWhere('i.company = :company')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('company', $companyId, 'uuid')
            ->getQuery()
            // SELECT … FOR UPDATE, which Doctrine refuses outside a transaction; the refresh hint replaces whatever an
            // earlier read of the row in this request left in memory with what the lock just read.
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $invoice instanceof Invoice ? $invoice : null;
    }

    public function ofLineIdsInCompany(array $lineIds, Uuid $companyId, bool $locked): array
    {
        if ([] === $lineIds) {
            return [];
        }
        $query = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Invoice::class, 'i')
            ->where('i.id IN (SELECT IDENTITY(l.invoice) FROM '.InvoiceLine::class.' l WHERE l.id IN (:ids))')
            ->andWhere('i.company = :company')
            ->orderBy('i.id')
            ->setParameter('ids', array_map(static fn (Uuid $id): string => $id->toRfc4122(), $lineIds), ArrayParameterType::STRING)
            ->setParameter('company', $companyId, 'uuid')
            ->getQuery();
        if ($locked) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true);
        }
        $invoices = Rows::entities($query->getResult(), Invoice::class);
        $this->loadWhatIsDelivered($invoices);

        return $invoices;
    }

    /**
     * The goods notes deliver from these invoices, and what their credit notes took back: read for all of them at once,
     * so a page of notes costs the same whatever the invoices they deliver.
     *
     * @param list<Invoice> $invoices
     */
    private function loadWhatIsDelivered(array $invoices): void
    {
        if ([] === $invoices) {
            return;
        }
        $ids = array_map(static fn (Invoice $invoice): string => $invoice->getId()->toRfc4122(), $invoices);
        foreach ([
            'SELECT i, l, lt, p, u FROM '.Invoice::class.' i LEFT JOIN i.lines l LEFT JOIN l.taxes lt LEFT JOIN l.product p LEFT JOIN l.unit u WHERE i.id IN (:ids)',
            // A discount on the whole is shared by totalling the invoice, which reads its document taxes.
            'SELECT i, t FROM '.Invoice::class.' i LEFT JOIN i.documentTaxes t WHERE i.id IN (:ids)',
            'SELECT i, c, cl FROM '.Invoice::class.' i LEFT JOIN i.corrections c LEFT JOIN c.lines cl WHERE i.id IN (:ids)',
        ] as $dql) {
            $this->entityManager->createQuery($dql)->setParameter('ids', $ids, ArrayParameterType::STRING)->getResult();
        }
    }

    /**
     * What says whether these invoices were credited whole: their lines, and their credit notes with theirs, read for
     * all of them at once.
     *
     * @param list<Invoice> $invoices
     */
    private function loadWhatIsCredited(array $invoices): void
    {
        if ([] === $invoices) {
            return;
        }
        $ids = array_map(static fn (Invoice $invoice): string => $invoice->getId()->toRfc4122(), $invoices);
        foreach ([
            'SELECT i, l FROM '.Invoice::class.' i LEFT JOIN i.lines l WHERE i.id IN (:ids)',
            'SELECT i, c, cl FROM '.Invoice::class.' i LEFT JOIN i.corrections c LEFT JOIN c.lines cl WHERE i.id IN (:ids)',
        ] as $dql) {
            $this->entityManager->createQuery($dql)->setParameter('ids', $ids, ArrayParameterType::STRING)->getResult();
        }
    }

    public function givingBack(Uuid $companyId, Uuid $depositId): array
    {
        $invoices = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Invoice::class, 'i')
            ->where('i.company = :company')
            ->andWhere('i.documentType = :type')
            ->andWhere('i.status <> :cancelled')
            ->andWhere('i.id IN (SELECT IDENTITY(l.invoice) FROM '.InvoiceLine::class.' l WHERE l.deductsInvoice = :deposit)')
            ->orderBy('i.createdAt')
            ->addOrderBy('i.id')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('type', InvoiceType::Invoice->value)
            ->setParameter('cancelled', InvoiceStatus::Cancelled->value)
            ->setParameter('deposit', $depositId, 'uuid')
            ->getQuery()
            ->getResult();

        return array_values(array_filter(Rows::entities($invoices, Invoice::class), static fn (Invoice $invoice): bool => $invoice->stillGivesBack($depositId)));
    }

    public function depositsOfQuotes(Uuid $companyId, array $quoteIds): array
    {
        if ([] === $quoteIds) {
            return [];
        }
        $invoices = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Invoice::class, 'i')
            ->where('i.company = :company')
            ->andWhere('i.deposit = true')
            ->andWhere('i.quoteId IN (:quotes)')
            ->orderBy('i.createdAt')
            ->addOrderBy('i.id')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('quotes', array_map(static fn (Uuid $id): string => $id->toRfc4122(), $quoteIds), ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();
        $invoices = Rows::entities($invoices, Invoice::class);
        $this->loadWhatIsCredited($invoices);

        return $invoices;
    }

    public function issuedOfQuotes(Uuid $companyId, array $quoteIds): array
    {
        if ([] === $quoteIds) {
            return [];
        }
        $invoices = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Invoice::class, 'i')
            ->where('i.company = :company')
            ->andWhere('i.documentType = :type')
            ->andWhere('i.deposit = false')
            ->andWhere('i.status NOT IN (:unissued)')
            ->andWhere('i.quoteId IN (:quotes)')
            ->orderBy('i.createdAt')
            ->addOrderBy('i.id')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('type', InvoiceType::Invoice->value)
            ->setParameter('unissued', InvoiceRules::UNISSUED_STATUSES, ArrayParameterType::STRING)
            ->setParameter('quotes', array_map(static fn (Uuid $id): string => $id->toRfc4122(), $quoteIds), ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();
        $invoices = Rows::entities($invoices, Invoice::class);
        $this->loadWhatIsCredited($invoices);

        return $invoices;
    }

    public function carryingDeliveryNoteLines(Uuid $companyId, array $deliveryNoteLineIds): array
    {
        if ([] === $deliveryNoteLineIds) {
            return [];
        }
        // Every line comes with its invoice, whole, and its credit notes in the one statement: whoever asks reads which
        // notes each carries, and an invoice with no credit note issued costs nothing more.
        $invoices = $this->entityManager->createQueryBuilder()
            ->select('i', 'all_lines', 'credits')
            ->from(Invoice::class, 'i')
            ->leftJoin('i.lines', 'all_lines')
            ->leftJoin('i.corrections', 'credits')
            ->where('i.company = :company')
            ->andWhere('i.documentType = :type')
            ->andWhere('i.status <> :cancelled')
            ->andWhere('i.id IN (SELECT IDENTITY(l.invoice) FROM '.InvoiceLine::class.' l WHERE l.sourceDeliveryNoteLineId IN (:lines))')
            ->orderBy('i.createdAt')
            ->addOrderBy('i.id')
            ->addOrderBy('all_lines.position')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('type', InvoiceType::Invoice->value)
            ->setParameter('cancelled', InvoiceStatus::Cancelled->value)
            ->setParameter('lines', array_map(static fn (Uuid $id): string => $id->toRfc4122(), $deliveryNoteLineIds), ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();
        $invoices = Rows::entities($invoices, Invoice::class);
        $this->loadWhatIsCredited(array_values(array_filter($invoices, static fn (Invoice $invoice): bool => array_any($invoice->getCorrections(), static fn (Invoice $credit): bool => null !== $credit->getNumber()))));

        return $invoices;
    }

    /**
     * The invoices credited whole among those invoicing these delivery note lines: what they leave of them is no sum of
     * their lines. Only an invoice with an issued credit note is read, so none is as a rule.
     *
     * @param list<string> $deliveryNoteLineIds
     *
     * @return list<Invoice>
     */
    private function creditedWholeCarrying(Uuid $companyId, array $deliveryNoteLineIds): array
    {
        $credited = Rows::entities($this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(Invoice::class, 'i')
            ->where('i.company = :company')
            ->andWhere('i.documentType = :type')
            ->andWhere('i.id IN (SELECT IDENTITY(l.invoice) FROM '.InvoiceLine::class.' l WHERE l.sourceDeliveryNoteLineId IN (:lines))')
            ->andWhere('EXISTS (SELECT c.id FROM '.Invoice::class.' c WHERE c.correctsInvoice = i AND c.status NOT IN (:none))')
            ->orderBy('i.createdAt')
            ->addOrderBy('i.id')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('type', InvoiceType::Invoice->value)
            ->setParameter('none', InvoiceRules::UNISSUED_STATUSES, ArrayParameterType::STRING)
            ->setParameter('lines', $deliveryNoteLineIds, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult(), Invoice::class);
        $this->loadWhatIsCredited($credited);

        return array_values(array_filter($credited, static fn (Invoice $invoice): bool => $invoice->isCreditedWhole()));
    }

    public function idsSharingGoods(Uuid $companyId, Uuid $invoiceId): array
    {
        // Raw SQL, which no company filter reads: each step names the company.
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            'WITH RECURSIVE sharing (id) AS (
                    SELECT CAST(:invoice AS uuid)
                    UNION
                    SELECT other.invoice_id
                      FROM sharing s
                      JOIN invoice_line mine ON mine.invoice_id = s.id AND mine.company_id = :company
                      JOIN invoice_line other ON (other.id = mine.left_with_line_id OR other.left_with_line_id = mine.id) AND other.company_id = :company
                      JOIN invoice i ON i.id = other.invoice_id AND i.status NOT IN (:unissued)
                )
             SELECT id FROM sharing WHERE id <> :invoice ORDER BY id',
            ['invoice' => $invoiceId->toRfc4122(), 'company' => $companyId->toRfc4122(), 'unissued' => InvoiceRules::UNISSUED_STATUSES],
            ['unissued' => ArrayParameterType::STRING],
        );

        return array_map(Uuid::fromString(...), Rows::texts($ids));
    }

    public function invoicedQuantities(Uuid $companyId, array $deliveryNoteLineIds, bool $issuedOnly = false, ?Uuid $except = null): array
    {
        if ([] === $deliveryNoteLineIds) {
            return [];
        }
        $lineIds = array_map(static fn (Uuid $id): string => $id->toRfc4122(), $deliveryNoteLineIds);
        $creditedWhole = $this->creditedWholeCarrying($companyId, $lineIds);
        $excluded = $issuedOnly ? InvoiceRules::UNISSUED_STATUSES : [InvoiceRules::CANCELLED];
        $query = $this->entityManager->createQueryBuilder()
            ->select('l.sourceDeliveryNoteLineId AS line', 'SUM(l.quantity) AS quantity')
            ->from(InvoiceLine::class, 'l')
            ->join('l.invoice', 'i')
            ->where('i.company = :company')
            ->andWhere('i.documentType = :type')
            ->andWhere('i.status NOT IN (:excluded)')
            ->andWhere('l.sourceDeliveryNoteLineId IN (:lines)')
            ->groupBy('l.sourceDeliveryNoteLineId')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('type', InvoiceType::Invoice->value)
            ->setParameter('excluded', $excluded, ArrayParameterType::STRING)
            ->setParameter('lines', $lineIds, ArrayParameterType::STRING);
        if ([] !== $creditedWhole) {
            $query->andWhere('i.id NOT IN (:creditedWhole)')->setParameter('creditedWhole', array_map(static fn (Invoice $invoice): string => $invoice->getId()->toRfc4122(), $creditedWhole), ArrayParameterType::STRING);
        }
        if (null !== $except) {
            $query->andWhere('i.id <> :except')->setParameter('except', $except, 'uuid');
        }
        $rows = $query->getQuery()->getArrayResult();

        $quantities = [];
        foreach ($rows as $row) {
            if (\is_array($row) && ($row['line'] ?? null) instanceof Uuid && (\is_string($row['quantity'] ?? null) || \is_int($row['quantity'] ?? null) || \is_float($row['quantity'] ?? null))) {
                $quantities[$row['line']->toRfc4122()] = (string) $row['quantity'];
            }
        }
        foreach ($creditedWhole as $invoice) {
            foreach (array_intersect_key($invoice->takenOfDeliveryNotes(), array_flip($lineIds)) as $line => $taken) {
                $quantities[$line] = (string) Decimal::of($quantities[$line] ?? '0')->add(Decimal::of($taken['quantity']));
            }
        }

        return $quantities;
    }

    public function numberTaken(Uuid $companyId, InvoiceType $type, string $number): bool
    {
        return null !== $this->entityManager->getRepository(Invoice::class)->findOneBy(['company' => $companyId, 'documentType' => $type, 'number' => $number]);
    }

    public function save(Invoice $invoice): void
    {
        $this->entityManager->persist($invoice);
        $this->entityManager->flush();
    }
}
