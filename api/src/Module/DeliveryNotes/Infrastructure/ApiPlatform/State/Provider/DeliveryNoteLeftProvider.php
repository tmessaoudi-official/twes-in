<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Module\DeliveryNotes\Application\DeliveryNoteNotFound;
use App\Module\DeliveryNotes\Application\Invoicing\InvoiceDeliveryNotes;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\Resource\DeliveryNoteLeftResource;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\Security\DeliveryNotePermission;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\InvoicePermission;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProviderInterface<DeliveryNoteLeftResource> */
final readonly class DeliveryNoteLeftProvider implements ProviderInterface
{
    public function __construct(private CompanyGuard $guard, private InvoiceDeliveryNotes $invoicing)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): DeliveryNoteLeftResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), InvoicePermission::WRITE);
        if (!$this->guard->may($company, DeliveryNotePermission::READ)) {
            throw new AccessDeniedHttpException('What is left of a delivery note is read from it: delivery_note.read is needed as well.');
        }
        $noteId = CompanyPath::identifier($uriVariables, 'deliveryNoteId');

        try {
            return DeliveryNoteLeftResource::of($noteId->toRfc4122(), $this->invoicing->left($company, $noteId));
        } catch (DeliveryNoteNotFound $absent) {
            throw new NotFoundHttpException('No such delivery note.', $absent);
        }
    }
}
