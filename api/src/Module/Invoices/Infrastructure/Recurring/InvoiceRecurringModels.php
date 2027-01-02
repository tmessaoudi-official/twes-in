<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\Recurring;

use App\Fiscal\Application\TaxUse\TaxUses;
use App\Fiscal\Infrastructure\TaxUse\TaxUseSql;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Module\Invoices\Infrastructure\Fiscal\InvoiceTaxUses;
use App\Module\Recurring\Application\RecurringModel;
use App\Module\Recurring\Application\RecurringModels;
use App\Shared\Infrastructure\Doctrine\KeptRecords;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * What a recurring invoice shows of the invoice it copies: its number, its customer, and whether it is copied at all.
 * An invoice is; a credit note corrects another document, a deposit invoice is the advance of one sale, and a cancelled
 * invoice is a sale that no longer happens.
 */
final readonly class InvoiceRecurringModels implements RecurringModels
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function describe(Company $company, Uuid $invoiceId): ?RecurringModel
    {
        return $this->describeAll($company, [$invoiceId])[$invoiceId->toRfc4122()] ?? null;
    }

    public function describeAll(Company $company, array $invoiceIds): array
    {
        if ([] === $invoiceIds) {
            return [];
        }
        $found = $this->entityManager->createQueryBuilder()
            ->select('i')->from(Invoice::class, 'i')
            ->where('i.company = :company')->andWhere('i.id IN (:ids)')
            ->setParameter('company', $company->getId(), 'uuid')
            ->setParameter('ids', \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $invoiceIds))
            ->getQuery()->getResult();
        $models = [];
        foreach (\is_array($found) ? $found : [] as $invoice) {
            if (!$invoice instanceof Invoice) {
                continue;
            }
            // Its copies are drafted for the customer kept when the model's customer was merged into another.
            $customer = $invoice->getCustomer()->standingFor();
            $models[$invoice->getId()->toRfc4122()] = new RecurringModel(
                $invoice->getNumber(),
                $customer->getProfile()->name,
                InvoiceType::Invoice === $invoice->getType() && !$invoice->isDeposit() && InvoiceStatus::Cancelled !== $invoice->getStatus(),
            );
        }

        return $models;
    }

    public function reaching(Company $company, array $invoiceIds, TaxUses $uses): array
    {
        if ([] === $invoiceIds || $uses->isEmpty()) {
            return [];
        }
        $connection = $this->entityManager->getConnection();
        $found = $connection->fetchFirstColumn(
            'SELECT i.id FROM invoice i WHERE i.company_id = :company AND i.status <> :cancelled AND i.id = ANY(CAST(:ids AS uuid[])) AND '.TaxUseSql::holds($uses, InvoiceTaxUses::carries('i')).' ORDER BY i.id',
            ['company' => $company->getId()->toRfc4122(), 'ids' => '{'.implode(',', \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $invoiceIds)).'}', 'cancelled' => InvoiceStatus::Cancelled->value, ...TaxUseSql::parameters($uses)],
        );
        $ids = \array_map(static fn (mixed $id): string => Rows::text($id), $found);
        if (null === $uses->customerId || [] === $ids) {
            return $ids;
        }

        return $this->draftedFor($uses->customerId, $ids);
    }

    /**
     * The models among these whose copies are drafted for this customer: a copy goes to the customer the model's stands
     * for now, so a customer's change reaches the models of the customers merged into it. Read as ids, never as
     * invoices: a customers' import asks this on each row and lets that row's customer go once written, and an invoice
     * left managed would then name a customer the next row's flush no longer knows.
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function draftedFor(Uuid $customerId, array $ids): array
    {
        $found = $this->entityManager->createQueryBuilder()
            ->select('i.id')->from(Invoice::class, 'i')
            ->join('i.customer', 'c')
            ->where('i.id IN (:ids)')
            ->andWhere(KeptRecords::idDql('c').' = :customer')
            ->setParameter('ids', $ids)
            ->setParameter('customer', $customerId, 'uuid')
            ->orderBy('i.id')
            ->getQuery()->getSingleColumnResult();

        return array_values(\array_map(static fn (mixed $id): string => $id instanceof Uuid ? $id->toRfc4122() : Rows::text($id), $found));
    }
}
