<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Module\DeliveryNotes\Application\Invoicing\DeliveryNoteInvoicingSettings;
use App\Module\DeliveryNotes\Application\Invoicing\InvoiceDeliveryNotes;
use App\Module\DeliveryNotes\Domain\Exception\InvalidDeliveryNote;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\Resource\InvoicingCheckResource;
use App\Module\DeliveryNotes\Infrastructure\ApiPlatform\Security\DeliveryNotePermission;
use App\Module\Invoices\Application\InvoiceNotFound;
use App\Module\Invoices\Domain\Exception\InvoiceNotDraft;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\InvoicePermission;
use App\Module\Invoices\Infrastructure\Module\InvoicesModule;
use App\ModuleRegistry\Application\ModuleStates;
use App\Settings\Application\ReadSetting;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/** @implements ProcessorInterface<InvoicingCheckResource, InvoicingCheckResource> */
final readonly class InvoicingCheckProcessor implements ProcessorInterface
{
    public function __construct(private InvoiceDeliveryNotes $invoicing, private CompanyGuard $guard, private ModuleStates $modules, private ReadSetting $settings)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): InvoicingCheckResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), InvoicePermission::WRITE);
        // The module guard answered for delivery notes, whose resource this is; the invoice it checks for needs invoices on too.
        if (!$this->modules->isEnabled($company->getId(), InvoicesModule::KEY)) {
            throw new NotFoundHttpException('No such company.');
        }
        if (!$this->guard->may($company, DeliveryNotePermission::READ)) {
            throw new AccessDeniedHttpException('Invoicing a delivery note reads it: delivery_note.read is needed as well.');
        }

        try {
            $rows = $this->invoicing->check(
                $company,
                \array_map(static fn (string $id): Uuid => Uuid::fromString($id), $data->deliveryNoteIds),
                null === $data->invoiceId ? null : Uuid::fromString($data->invoiceId),
                DeliveryNoteInvoicingSettings::invoicesEachParty($this->settings, $company),
            );
        } catch (InvalidDeliveryNote $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params, $refused);
        } catch (InvoiceNotFound $absent) {
            throw new NotFoundHttpException('No such invoice.', $absent);
        } catch (InvoiceNotDraft $conflict) {
            throw DomainRule::conflict(DomainRule::WHOLE_REQUEST, $conflict->getMessage(), $conflict->reason, $conflict->params, $conflict);
        }
        $answer = new InvoicingCheckResource();
        $parties = [];
        foreach ($rows as $row) {
            $answer->rows[] = [
                'id' => $row->id->toRfc4122(),
                'number' => $row->note?->getNumber(),
                'customerName' => $row->note?->getCustomer()->standingFor()->getProfile()->name,
                'outcome' => $row->included() ? 'included' : 'skipped',
                'reason' => $row->skipped,
            ];
            if ($row->included()) {
                ++$answer->included;
                $answer->customerId ??= $row->note?->getCustomer()->standingFor()->getId()->toRfc4122();
                $answer->establishmentId ??= $row->note?->getEstablishment()->getId()->toRfc4122();
                $parties[$row->note?->getCustomer()->standingFor()->getId()->toRfc4122().'|'.$row->note?->getEstablishment()->getId()->toRfc4122()] = true;
            } else {
                ++$answer->skipped;
            }
        }
        $answer->invoices = \count($parties);
        // Several invoices have no one customer whose drafts the notes could join.
        if ($answer->invoices > 1) {
            [$answer->customerId, $answer->establishmentId] = [null, null];
        }

        return $answer;
    }
}
