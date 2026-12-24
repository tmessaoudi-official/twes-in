<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Doctrine;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Invoices\Domain\Model\PaymentInstrument;
use App\Module\Invoices\Domain\Repository\PaymentInstrumentRepository;
use App\Module\Invoices\Domain\ValueObject\InstrumentPortfolioSearch;
use App\Module\Invoices\Domain\ValueObject\InstrumentStatus;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Shared\Infrastructure\Doctrine\Intervals;
use App\Shared\Infrastructure\Doctrine\KeptRecords;
use App\Shared\Infrastructure\Doctrine\ListOrder;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrinePaymentInstrumentRepository implements PaymentInstrumentRepository
{
    /** The DQL expression each sort of the portfolio reads. */
    private const array SORTED_BY = ['dueOn' => 'i.dueOn', 'amount' => 'i.amount', 'status' => 'i.status'];

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function save(PaymentInstrument $instrument): void
    {
        $this->entityManager->persist($instrument);
        $this->entityManager->flush();
    }

    public function remove(PaymentInstrument $instrument): void
    {
        $this->entityManager->remove($instrument);
        $this->entityManager->flush();
    }

    public function ofIdInCompany(Uuid $id, Uuid $companyId): ?PaymentInstrument
    {
        return $this->entityManager->getRepository(PaymentInstrument::class)->findOneBy(['id' => $id, 'company' => $companyId]);
    }

    public function ofInvoice(Uuid $companyId, Uuid $invoiceId): array
    {
        /** @var list<PaymentInstrument> $found */
        $found = $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(PaymentInstrument::class, 'i')
            ->where('i.company = :company')
            ->andWhere('i.invoice = :invoice')
            ->orderBy('i.dueOn', \SortDirection::Ascending)
            ->addOrderBy('i.id', \SortDirection::Ascending)
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('invoice', $invoiceId, 'uuid')
            ->getQuery()
            ->getResult();

        return $found;
    }

    public function portfolio(Uuid $companyId, InstrumentPortfolioSearch $search, PageRequest $page): Page
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('i', 'inv', 'c')
            ->from(PaymentInstrument::class, 'i')
            ->join('i.invoice', 'inv')
            ->join('inv.customer', 'c')
            ->leftJoin('c.mergedInto', 'ck')
            ->where('i.company = :company')
            ->setParameter('company', $companyId, 'uuid');
        // The values of one filter are OR'd, the filters AND'd.
        if ([] !== $search->statuses) {
            $query->andWhere('i.status IN (:statuses)')->setParameter('statuses', $search->statuses);
        }
        if ([] !== $search->kinds) {
            $query->andWhere('i.kind IN (:kinds)')->setParameter('kinds', $search->kinds);
        }
        if ([] !== $search->customers) {
            // A customer's instruments are also those made out to a customer merged into it.
            $query->andWhere(KeptRecords::askedDql('c', Customer::class, ':customerIds'))
                ->setParameter('customerIds', array_map(static fn (Uuid $each): string => $each->toRfc4122(), $search->customers), ArrayParameterType::STRING);
        }
        Intervals::days($query, 'i.dueOn', 'due', $search->dueOn);
        Intervals::amounts($query, 'i.amount', 'amount', $search->amount);
        // The nearest due day first when nothing was asked; the id settles ties, so a page never shifts.
        ListOrder::apply($query, [] === $search->order ? ['dueOn' => 'asc'] : $search->order, self::SORTED_BY, [], 'i.id')
            ->setFirstResult($page->offset())->setMaxResults($page->size);

        $paginator = new Paginator($query, fetchJoinCollection: false)->setUseOutputWalkers(false);
        /** @var list<PaymentInstrument> $found */
        $found = iterator_to_array($paginator, false);

        return new Page($found, \count($paginator), $page);
    }

    public function openAmount(Uuid $companyId, Uuid $invoiceId): string
    {
        $sum = $this->entityManager->createQueryBuilder()
            ->select('COALESCE(SUM(i.amount), 0)')
            ->from(PaymentInstrument::class, 'i')
            ->where('i.company = :company')
            ->andWhere('i.invoice = :invoice')
            ->andWhere('i.status IN (:open)')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('invoice', $invoiceId, 'uuid')
            ->setParameter('open', [InstrumentStatus::Held, InstrumentStatus::Deposited])
            ->getQuery()
            ->getSingleScalarResult();

        // The database's NUMERIC comes back as an exact string, and stays one (docs/SPEC.md § 7, audit E-1).
        $sum = \is_int($sum) ? (string) $sum : $sum;

        return \is_string($sum) ? Decimal::format(Decimal::of($sum), 3) : throw new \UnexpectedValueException('An open amount came back as neither a decimal string nor an integer.');
    }

    public function cashedByPayment(Uuid $companyId, Uuid $paymentId): ?PaymentInstrument
    {
        return $this->entityManager->getRepository(PaymentInstrument::class)->findOneBy(['company' => $companyId, 'payment' => $paymentId]);
    }
}
