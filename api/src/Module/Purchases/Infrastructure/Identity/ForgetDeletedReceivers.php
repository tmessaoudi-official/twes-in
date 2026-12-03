<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Purchases\Infrastructure\Identity;

use App\Identity\Application\Account\KeepsAccountNames;
use App\Module\Purchases\Domain\Repository\PurchaseOrderRepository;
use Symfony\Component\Uid\Uuid;

/**
 * A goods receipt is no issued document: the name of a member who received, or whom a correction replaced, is forgotten
 * once their account is deleted, each order locked as any write to it is, so a person correcting a receipt meanwhile
 * meets the order as it now stands. The account deleting it holds the transaction.
 */
final readonly class ForgetDeletedReceivers implements KeepsAccountNames
{
    public function __construct(private PurchaseOrderRepository $orders)
    {
    }

    public function forgetNameOf(Uuid $userId): void
    {
        foreach ($this->orders->namingMember($userId) as $named) {
            $order = $this->orders->lockedOfIdInCompany($named['id'], $named['companyId']);
            if (null !== $order && $order->forgetMember($userId)) {
                $this->orders->save($order);
            }
        }
    }
}
