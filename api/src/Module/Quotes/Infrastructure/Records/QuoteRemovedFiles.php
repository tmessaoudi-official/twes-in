<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Infrastructure\Records;

use App\Module\Quotes\Application\ManageQuotes;
use App\Module\Quotes\Infrastructure\ApiPlatform\Security\QuotePermission;
use App\Module\Quotes\Infrastructure\Module\QuotesModule;
use App\Records\Application\RemovedFiles\DeclaresRemovedFiles;
use App\Records\Infrastructure\RemovedFiles\RemovedAttachments;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/** A quote's files taken off, named by its number, or by none while it is a draft. */
final readonly class QuoteRemovedFiles implements DeclaresRemovedFiles
{
    public function __construct(private RemovedAttachments $attachments, private Connection $connection)
    {
    }

    public function kind(): string
    {
        return 'quote_attachment';
    }

    public function permission(): string
    {
        return QuotePermission::WRITE;
    }

    public function module(): string
    {
        return QuotesModule::KEY;
    }

    public function restoreRoute(): string
    {
        return 'api_quote_attachment_restore';
    }

    public function stillUndoable(Company $company, \DateTimeImmutable $now, \DateInterval $window): array
    {
        return $this->attachments->stillUndoable($company, ManageQuotes::ENTITY_TYPE, $now, $window, $this->kind(), $this->restoreRoute(), 'quoteId', function (array $ids) use ($company): array {
            $labels = [];
            foreach ($this->connection->fetchAllAssociative(
                'SELECT id, number FROM quote WHERE company_id = :company AND id IN (:ids)',
                ['company' => $company->getId()->toRfc4122(), 'ids' => \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids)],
                ['ids' => ArrayParameterType::STRING],
            ) as $row) {
                $labels[Rows::text($row['id'])] = Rows::textOrNull($row['number']);
            }

            return $labels;
        });
    }
}
