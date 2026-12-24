<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Infrastructure\Numbering;

use App\Tenancy\Domain\ValueObject\PrintedSequence;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Reads the highest sequence among numbers printed one way: what stands between the text before it and the text after,
 * padded with zeros to its width and past it never beginning with one, as `NumberFormat::render` prints it.
 */
final readonly class HighestSequence
{
    public function __construct(private Connection $connection)
    {
    }

    /** @param string $documents a query of the context's own numbered documents, naming `company_id`, `document_type` and `number` */
    public function of(string $documents, Uuid $companyId, string $documentType, PrintedSequence $printed): ?int
    {
        $highest = $this->connection->fetchOne(<<<SQL
            SELECT MAX(s.digits::bigint)
              FROM (SELECT substr(d.number, length(:before) + 1, GREATEST(length(d.number) - length(:before) - length(:after), 0)) AS digits
                      FROM ({$documents}) d
                     WHERE d.company_id = :company AND d.document_type = :type AND d.number IS NOT NULL
                       AND starts_with(d.number, :before) AND right(d.number, length(:after)) = :after) s
             WHERE s.digits ~ '^[0-9]{1,18}$' AND (length(s.digits) = CAST(:padding AS int) OR (length(s.digits) > CAST(:padding AS int) AND s.digits !~ '^0'))
            SQL, ['before' => $printed->before, 'after' => $printed->after, 'padding' => $printed->padding, 'company' => $companyId->toRfc4122(), 'type' => $documentType]);

        return is_numeric($highest) ? (int) $highest : null;
    }
}
