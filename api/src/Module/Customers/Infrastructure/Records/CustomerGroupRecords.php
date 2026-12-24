<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Customers\Infrastructure\Records;

use App\Module\Customers\Infrastructure\ApiPlatform\Security\CustomerPermission;
use App\Module\Customers\Infrastructure\Module\CustomersModule;
use App\Records\Application\DeclaresRecordReferences;
use App\Records\Application\RecordMerge;
use App\Records\Application\RecordReference;
use App\Records\Application\RecordSubject;

/**
 * A customer group is deleted while no customer and no price list names it, kept the company's window and put back as it was, the
 * settings set for it with it, by whoever may remove customers; whoever writes them restores it. Groups are not merged:
 * a group holds nothing a second one could take over that a person would not rather move customer by customer.
 */
final readonly class CustomerGroupRecords implements DeclaresRecordReferences
{
    public function subjects(): array
    {
        return [new RecordSubject('customer_group', CustomerPermission::WRITE, CustomersModule::KEY, ['name'], removePermission: CustomerPermission::REMOVE)];
    }

    public function references(): array
    {
        return [
            RecordReference::uses('customer', 'customer_group_id', 'customer_group', RecordMerge::Ignored, 'A customer belongs to its group.'),
            RecordReference::uses('price_list', 'customer_group_id', 'customer_group', RecordMerge::Ignored, 'A price list is for the customers of its group.'),
        ];
    }
}
