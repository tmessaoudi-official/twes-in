<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Inventory\Infrastructure\Records;

use App\Module\Inventory\Application\KeepLossAttachments;
use App\Module\Inventory\Infrastructure\ApiPlatform\Security\StockPermission;
use App\Module\Inventory\Infrastructure\Module\InventoryModule;
use App\Records\Application\RemovedFiles\DeclaresRemovedFiles;
use App\Records\Infrastructure\RemovedFiles\RemovedAttachments;
use App\Shared\Infrastructure\Doctrine\Rows;
use App\Tenancy\Domain\Model\Company;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * A loss's proofs taken off. A loss has no name of its own, and the product it lost is the products module's to name, so
 * the bin says it is a loss's.
 */
final readonly class StockLossRemovedFiles implements DeclaresRemovedFiles
{
    public function __construct(private RemovedAttachments $attachments, private Connection $connection)
    {
    }

    public function kind(): string
    {
        return 'stock_loss_attachment';
    }

    public function permission(): string
    {
        return StockPermission::WRITE;
    }

    public function module(): string
    {
        return InventoryModule::KEY;
    }

    public function restoreRoute(): string
    {
        return 'api_stock_loss_attachment_restore';
    }

    public function stillUndoable(Company $company, \DateTimeImmutable $now, \DateInterval $window): array
    {
        return $this->attachments->stillUndoable($company, KeepLossAttachments::ENTITY_TYPE, $now, $window, $this->kind(), $this->restoreRoute(), 'movementId', function (array $ids) use ($company): array {
            $labels = [];
            foreach ($this->connection->fetchFirstColumn(
                'SELECT id FROM stock_movement WHERE company_id = :company AND id IN (:ids)',
                ['company' => $company->getId()->toRfc4122(), 'ids' => \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids)],
                ['ids' => ArrayParameterType::STRING],
            ) as $id) {
                $labels[Rows::text($id)] = null;
            }

            return $labels;
        });
    }
}
