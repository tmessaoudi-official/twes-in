<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Doctrine;

use App\Shared\Domain\Service\TypedText;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Shared\Infrastructure\Doctrine\CountedPage;
use App\Shared\Infrastructure\Doctrine\ListOrder;
use App\Shared\Infrastructure\Doctrine\SearchText;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Membership;
use App\Tenancy\Domain\Model\Role;
use App\Tenancy\Domain\Repository\CompanyRepository;
use App\Tenancy\Domain\ValueObject\CompanySearch;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineCompanyRepository implements CompanyRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function ofId(Uuid $id): ?Company
    {
        return $this->entityManager->getRepository(Company::class)->find($id);
    }

    public function lockedOfId(Uuid $id): ?Company
    {
        return $this->heldOfId($id, LockMode::PESSIMISTIC_WRITE);
    }

    public function sharedOfId(Uuid $id): ?Company
    {
        return $this->heldOfId($id, LockMode::PESSIMISTIC_READ);
    }

    private function heldOfId(Uuid $id, LockMode $lock): ?Company
    {
        $company = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Company::class, 'c')
            ->where('c.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->getQuery()
            // SELECT … FOR UPDATE or FOR SHARE, which Doctrine refuses outside a transaction; the refresh hint replaces whatever an
            // earlier read of the row in this request left in memory with what the lock just read.
            ->setLockMode($lock)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $company instanceof Company ? $company : null;
    }

    public function ofName(string $name): ?Company
    {
        return $this->entityManager->getRepository(Company::class)->findOneBy(['name' => $name]);
    }

    public function nameIsTaken(string $name, ?Uuid $except = null): bool
    {
        $holders = $this->entityManager->createQueryBuilder()->select('COUNT(c.id)')->from(Company::class, 'c')
            ->where('c.name = :name')->andWhere('c.status <> :suspended OR c.approvedAt IS NOT NULL')
            ->setParameter('name', $name)->setParameter('suspended', Company::STATUS_SUSPENDED);
        if (null !== $except) {
            $holders->andWhere('c.id <> :except')->setParameter('except', $except, 'uuid');
        }

        return 0 < (int) $holders->getQuery()->getSingleScalarResult();
    }

    public function holdName(string $name): void
    {
        // No row carries a name nobody has yet, and a unique index would stop an installation already holding two.
        $this->entityManager->getConnection()->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['company:'.$name])->free();
    }

    public function all(): array
    {
        return $this->entityManager->getRepository(Company::class)->findBy([], ['name' => 'ASC']);
    }

    public function closedDownKeptUntilBefore(\DateTimeImmutable $day): array
    {
        /** @var list<Company> $companies */
        $companies = $this->entityManager->createQueryBuilder()->select('c')->from(Company::class, 'c')
            ->where('c.status = :closed')->andWhere('c.retainUntil < :day')->andWhere('c.removalToldAt IS NOT NULL')
            ->setParameter('closed', Company::STATUS_CLOSED)->setParameter('day', $day, Types::DATE_IMMUTABLE)
            ->orderBy('c.retainUntil')->addOrderBy('c.id')->getQuery()->getResult();

        return $companies;
    }

    public function closedDownNearingRemoval(\DateTimeImmutable $before): array
    {
        /** @var list<Company> $companies */
        $companies = $this->entityManager->createQueryBuilder()->select('c')->from(Company::class, 'c')
            ->where('c.status = :closed')->andWhere('c.retainUntil < :before')
            ->andWhere('c.removalToldAt IS NULL')
            ->setParameter('closed', Company::STATUS_CLOSED)
            ->setParameter('before', $before, Types::DATE_IMMUTABLE)
            ->orderBy('c.retainUntil')->addOrderBy('c.id')->getQuery()
            // Read afresh: a company this worker loaded before keeps what it held then.
            ->setHint(Query::HINT_REFRESH, true)->getResult();

        return $companies;
    }

    public function removalTold(Company $company, \DateTimeImmutable $now, \DateTimeImmutable $keptUntil): void
    {
        $this->entityManager->createQuery('UPDATE '.Company::class.' c SET c.removalToldAt = :now, c.retainUntil = :until WHERE c.id = :id')
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)->setParameter('until', $keptUntil, Types::DATE_IMMUTABLE)
            ->setParameter('id', $company->getId(), 'uuid')
            ->execute();
    }

    /**
     * One DELETE, never the ORM's removal: a company's rows reach each other through foreign keys checked at the end of
     * the statement, so only a single statement can take them all; the ORM would delete them one table at a time. The
     * unit of work is cleared after it: a membership or a document of the company it still held would point at a row
     * that is gone, and the next flush would fail on it or write it back.
     */
    public function removeWhole(Company $company, \DateTimeImmutable $today): void
    {
        $connection = $this->entityManager->getConnection();
        $id = $company->getId()->toRfc4122();
        // The fiscal guard lets an issued invoice go only with a release the database writes itself, for this transaction.
        $connection->executeStatement('SELECT fiscal_release_company(CAST(? AS uuid), CAST(? AS date))', [$id, $today->format('Y-m-d')]);
        $connection->executeStatement('DELETE FROM company WHERE id = ?', [$id]);
        $this->entityManager->clear();
    }

    public function search(CompanySearch $search, PageRequest $page): Page
    {
        $query = $this->entityManager->createQueryBuilder()->select('c')->from(Company::class, 'c');
        $words = TypedText::trimmed($search->text ?? '');
        if ('' !== $words) {
            $owners = $this->entityManager->createQueryBuilder()->select('1')->from(Membership::class, 'm')
                ->join('m.user', 'u')->join('m.role', 'r')
                ->where('m.company = c')->andWhere('r.name = :owner')
                ->andWhere("LOWER(u.email) LIKE CONCAT('%', LOWER(:text), '%')")->getDQL();
            $query->andWhere("SEARCH_TEXT(c.name) LIKE CONCAT('%', SEARCH_TEXT(:text), '%') OR EXISTS ($owners)")
                ->setParameter('text', SearchText::escapeLike($words))->setParameter('owner', Role::OWNER);
        }
        if ([] !== $search->statuses) {
            // A suspended company never opened was refused: each of the two is asked apart.
            $stored = array_values(array_diff($search->statuses, [Company::STATUS_SUSPENDED, CompanySearch::REFUSED]));
            $opened = array_values(array_filter([
                \in_array(Company::STATUS_SUSPENDED, $search->statuses, true) ? 'c.approvedAt IS NOT NULL' : null,
                \in_array(CompanySearch::REFUSED, $search->statuses, true) ? 'c.approvedAt IS NULL' : null,
            ]));
            $either = [];
            if ([] !== $stored) {
                $either[] = 'c.status IN (:statuses)';
                $query->setParameter('statuses', $stored, ArrayParameterType::STRING);
            }
            if ([] !== $opened) {
                $either[] = \sprintf('(c.status = :suspended AND (%s))', implode(' OR ', $opened));
                $query->setParameter('suspended', Company::STATUS_SUSPENDED);
            }
            $query->andWhere(implode(' OR ', $either));
        }
        if ([] !== $search->countryCodes) {
            $query->andWhere('c.countryCode IN (:countries)')->setParameter('countries', $search->countryCodes, ArrayParameterType::STRING);
        }
        if ([] !== $search->leftOut) {
            $query->andWhere('c.id NOT IN (:leftOut)')->setParameter('leftOut', \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $search->leftOut), ArrayParameterType::STRING);
        }
        ListOrder::apply($query, $search->order, ['name' => 'c.name', 'countryCode' => 'c.countryCode', 'status' => 'c.status', 'createdAt' => 'c.createdAt'], [], 'c.name')
            ->setFirstResult($page->offset())->setMaxResults($page->size);

        $paginator = CountedPage::of($query);
        /** @var list<Company> $companies */
        $companies = iterator_to_array($paginator, false);

        return new Page($companies, \count($paginator), $page);
    }

    public function save(Company $company): void
    {
        $this->entityManager->persist($company);
        $this->entityManager->flush();
    }
}
