<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Infrastructure\ApiPlatform\Output\DocumentPreview;
use App\Module\Customers\Infrastructure\ApiPlatform\Security\CustomerPermission;
use App\Module\Invoices\Application\InvoiceNotFound;
use App\Module\Invoices\Application\ManageInvoices;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Domain\Exception\InvoiceNotDraft;
use App\Module\Invoices\Infrastructure\ApiPlatform\Resource\InvoiceResource;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\CreditNoteRight;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\InvoicePermission;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What a new invoice, or a draft as it is being edited, would come to, kept nowhere. It asks what saving would ask, so
 * whoever may not save it is not told its figures either, and it refuses what saving would refuse, on the same field.
 *
 * @implements ProcessorInterface<InvoiceResource, DocumentPreview>
 */
final readonly class PreviewInvoiceProcessor implements ProcessorInterface
{
    public function __construct(private ManageInvoices $manage, private CompanyGuard $guard, private CreditNoteRight $creditNotes, private CurrencyScales $scales)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): DocumentPreview
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), InvoicePermission::WRITE);
        $id = isset($uriVariables['invoiceId']) ? CompanyPath::identifier($uriVariables, 'invoiceId') : null;
        if (null !== $id) {
            $this->creditNotes->check($company, $id);
        }

        try {
            $previewed = $this->manage->preview($company, $data->input($this->guard->may($company, CustomerPermission::WRITE)), $id);
        } catch (InvoiceNotFound $absent) {
            throw new NotFoundHttpException('No such invoice.', $absent);
        } catch (InvoiceNotDraft $fixed) {
            throw DomainRule::conflict(DomainRule::WHOLE_REQUEST, $fixed->getMessage(), $fixed->reason, $fixed->params, $fixed);
        } catch (InvalidInvoice $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params, $refused);
        }

        return DocumentPreview::of($previewed->totals, $this->scales->of($company->getCurrency()), $previewed->titles, $previewed->chargesLeftOut, $previewed->sentFrom);
    }
}
