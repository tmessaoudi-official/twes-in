<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Fiscal\Application\Regime\SyncCustomerTaxRegimes;
use App\Fiscal\Domain\Repository\CustomerTaxRegimeRepository;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\ValueObject\CustomerKind;
use App\Module\Customers\Domain\ValueObject\CustomerProfile;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNote;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteHeader;
use App\Module\Inventory\Domain\Model\StockLocation;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\ValueObject\InvoiceHeader;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The document a test's stock movement names, where the test is about the movement alone: a write naming a document that
 * is not there is refused as one deleted meanwhile. Persisted only, so the flush that saves the movement saves it too.
 */
trait MakesMovedDocuments
{
    private function aDeliveryNoteAt(StockLocation|Establishment $place): Uuid
    {
        $establishment = $place instanceof StockLocation ? $place->getEstablishment() : $place;
        $note = DeliveryNote::create($establishment->getCompany(), $establishment, $this->aCustomerOf($establishment->getCompany()), new DeliveryNoteHeader(), [], self::documentsMadeAt());
        static::getContainer()->get(EntityManagerInterface::class)->persist($note);

        return $note->getId();
    }

    private function anInvoiceAt(StockLocation|Establishment $place): Uuid
    {
        $establishment = $place instanceof StockLocation ? $place->getEstablishment() : $place;
        $invoice = Invoice::create($establishment->getCompany(), $establishment, $this->aCustomerOf($establishment->getCompany()), new InvoiceHeader(), [], [], self::documentsMadeAt());
        static::getContainer()->get(EntityManagerInterface::class)->persist($invoice);

        return $invoice->getId();
    }

    private function aCustomerOf(Company $company): Customer
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $customer = $manager->getRepository(Customer::class)->findOneBy(['company' => $company]);
        if (null !== $customer) {
            return $customer;
        }
        static::getContainer()->get(SyncCustomerTaxRegimes::class)->handle();
        $regime = static::getContainer()->get(CustomerTaxRegimeRepository::class)->ofPresetAndCode('TN', 'standard');
        self::assertNotNull($regime);
        $customer = Customer::create($company, 'CLI-9001', new CustomerProfile(CustomerKind::Individual, 'Client de passage'), null, $regime, [], self::documentsMadeAt());
        $manager->persist($customer);
        $manager->flush();

        return $customer;
    }

    private static function documentsMadeAt(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-01-01');
    }
}
