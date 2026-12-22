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
use App\Records\Application\RecordSubject;

/**
 * A contact is deleted through the bin by whoever may delete customers, and put back as it was by whoever writes them;
 * what a document received from one is copied there as a name, which no delete touches. What deleting a customer's main
 * contact does to the others is `ContactRemovals`'. Contacts are not merged: a customer's merge moves them.
 */
final readonly class ContactRecords implements DeclaresRecordReferences
{
    public function subjects(): array
    {
        return [new RecordSubject('contact', CustomerPermission::WRITE, CustomersModule::KEY, ['first_name', 'last_name'], removePermission: CustomerPermission::REMOVE)];
    }

    public function references(): array
    {
        return [];
    }
}
