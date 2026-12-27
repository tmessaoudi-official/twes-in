<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Records;

use App\Records\Application\DeclaresRecordReferences;
use App\Records\Application\RecordMerge;
use App\Records\Application\RecordReference;
use App\Records\Application\RecordSubject;
use App\Tenancy\Infrastructure\ApiPlatform\Resource\CompanyProfileResource;
use App\Tenancy\Infrastructure\ApiPlatform\Resource\EstablishmentResource;

/**
 * An establishment opened by mistake is deleted with the series it would have numbered with and its empty stock places,
 * while no document, no goods and no floor name it; one that served is switched off instead. The default one is where
 * everything goes when nothing else is named, so it is never one of the records a person deletes. Establishments are not
 * merged: the documents of each carry its code.
 */
final readonly class EstablishmentRecords implements DeclaresRecordReferences
{
    public function subjects(): array
    {
        return [new RecordSubject('establishment', CompanyProfileResource::WRITE_PERMISSION, null, ['code', 'name'], whereColumn: 'is_default', whereValues: ['false'], removePermission: EstablishmentResource::REMOVE_PERMISSION)];
    }

    public function references(): array
    {
        return [
            RecordReference::owned('numbering_series', 'establishment_id', 'establishment', RecordMerge::Ignored, 'The series it numbers with are its own; one that has numbered a document keeps it (NumberedEstablishments).'),
        ];
    }
}
