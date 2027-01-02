<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Module\DeliveryNotes\Application\Invoicing\InvoiceDeliveryNotes;
use App\Module\DeliveryNotes\Domain\Exception\DeliveryNoteTransitionRefused;
use App\Module\DeliveryNotes\Domain\Exception\InvalidDeliveryNote;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\Output\InvoiceAnswer;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\Resource\InvoiceFromDeliveryNotesResource;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\Security\DeliveryNotePermission;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\InvoicePermission;
use App\Module\Invoices\Infrastructure\Module\InvoicesModule;
use App\ModuleRegistry\Application\ModuleStates;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * Drafts an invoice from delivery notes: a note that is not validated or delivered
 * answers 409; notes that make no one invoice answer 422 on `deliveryNoteIds`, and quantities that name a line the notes do not have
 * or ask for more than is left answer 422 on `quantities`; with nothing left at all it is 409.
 *
 * @implements ProcessorInterface<InvoiceFromDeliveryNotesResource, object>
 */
final readonly class DraftInvoiceFromDeliveryNotesProcessor implements ProcessorInterface
{
    public function __construct(private InvoiceDeliveryNotes $invoicing, private InvoiceAnswer $answer, private CompanyGuard $guard, private ModuleStates $modules)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): object
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), InvoicePermission::WRITE);
        // The module guard answered for delivery notes, whose resource this is; the invoice it drafts needs invoices on too.
        if (!$this->modules->isEnabled($company->getId(), InvoicesModule::KEY)) {
            throw new NotFoundHttpException('No such company.');
        }
        if (!$this->guard->may($company, DeliveryNotePermission::READ)) {
            throw new AccessDeniedHttpException('Invoicing a delivery note reads it: delivery_note.read is needed as well.');
        }

        try {
            $invoiceId = $this->invoicing->draftInvoice($company, \array_map(static fn (string $id): Uuid => Uuid::fromString($id), $data->deliveryNoteIds), $this->guard->account()->getId(), $data->quantities);
        } catch (InvalidDeliveryNote|InvalidInvoice $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params, $refused);
        } catch (DeliveryNoteTransitionRefused $conflict) {
            throw DomainRule::conflict(DomainRule::WHOLE_REQUEST, $conflict->getMessage(), $conflict->reason, $conflict->params, $conflict);
        }

        return $this->answer->of($company, $invoiceId);
    }
}
