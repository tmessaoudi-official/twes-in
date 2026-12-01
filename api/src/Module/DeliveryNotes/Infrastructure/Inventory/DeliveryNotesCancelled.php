<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Infrastructure\Inventory;

use App\Module\DeliveryNotes\Domain\Model\DeliveryNote;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteStatus;
use App\Module\Inventory\Application\CancelledDeliveryNotes;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Answers the inventory's `CancelledDeliveryNotes` port out of this module, within the company asked about only. Read
 * from the database, never from a note this unit of work already holds: one loaded before its cancellation committed
 * would still say it is validated.
 */
final readonly class DeliveryNotesCancelled implements CancelledDeliveryNotes
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function isCancelled(Uuid $deliveryNoteId, Uuid $companyId): bool
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(n.id)')
            ->from(DeliveryNote::class, 'n')
            ->where('n.id = :note')
            ->andWhere('n.company = :company')
            ->andWhere('n.status = :cancelled')
            ->setParameter('note', $deliveryNoteId, 'uuid')
            ->setParameter('company', $companyId, 'uuid')
            ->setParameter('cancelled', DeliveryNoteStatus::Cancelled)
            ->getQuery()
            ->getSingleScalarResult();

        return 0 < (int) $count;
    }
}
