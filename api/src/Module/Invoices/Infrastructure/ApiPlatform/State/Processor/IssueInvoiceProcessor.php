<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Infrastructure\ApiPlatform\State\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Module\Invoices\Application\Credit\CreditExcessTo;
use App\Module\Invoices\Application\InvoiceNotFound;
use App\Module\Invoices\Application\InvoiceNumberTaken;
use App\Module\Invoices\Application\InvoiceWorkflow;
use App\Module\Invoices\Application\Print\MentionDatumMissing;
use App\Module\Invoices\Application\Print\PartyIdentityMissing;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Domain\Exception\InvoiceNotDraft;
use App\Module\Invoices\Infrastructure\ApiPlatform\Output\InvoiceView;
use App\Module\Invoices\Infrastructure\ApiPlatform\Resource\InvoiceResource;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\CreditNoteRight;
use App\Module\Invoices\Infrastructure\ApiPlatform\Security\InvoicePermission;
use App\Module\Products\Infrastructure\ApiPlatform\Security\ProductPermission;
use App\Shared\Application\ShortSales\LinesRefused;
use App\Shared\Application\ShortSales\ShortOfStock;
use App\Shared\Infrastructure\ApiPlatform\Output\DomainRule;
use App\Tenancy\Application\Numbering\NoNumberingSeries;
use App\Tenancy\Domain\Exception\InvalidNumbering;
use App\Tenancy\Infrastructure\ApiPlatform\Payload\CompanyPath;
use App\Tenancy\Infrastructure\ApiPlatform\Security\CompanyGuard;
use App\Tenancy\Infrastructure\ApiPlatform\Security\ShortSaleConsents;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Issues a draft. What the company's numbering cannot give (no series, a day before its last month, a number another
 * establishment already gave) is a 409, like a document that is no longer a draft; what the draft lacks is a 422, and
 * so is a legal mention that cannot be filled, led by the setting that fills it, and a party the invoice cannot name.
 *
 * @implements ProcessorInterface<mixed, InvoiceResource>
 */
final readonly class IssueInvoiceProcessor implements ProcessorInterface
{
    public function __construct(private InvoiceWorkflow $workflow, private InvoiceView $view, private CompanyGuard $guard, private CreditNoteRight $creditNotes, private ShortSaleConsents $consents)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): InvoiceResource
    {
        $company = $this->guard->companyForActing(CompanyPath::identifier($uriVariables, 'companyId'), InvoicePermission::ISSUE);

        $this->creditNotes->check($company, CompanyPath::identifier($uriVariables, 'invoiceId'));

        $request = $context['request'] ?? null;
        $asked = $request instanceof Request ? $request->query->get('excessTo') : null;
        $excessTo = \is_string($asked) ? CreditExcessTo::tryFrom($asked) : null;
        if (null !== $asked && null === $excessTo) {
            $choices = implode(', ', \array_map(static fn (CreditExcessTo $each): string => $each->value, CreditExcessTo::cases()));

            throw DomainRule::refused('excessTo', \sprintf('One of %s.', $choices), 'not_one_of', ['choices' => $choices]);
        }

        try {
            $invoice = $this->workflow->issue($company, CompanyPath::identifier($uriVariables, 'invoiceId'), $this->guard->account()->getId(), $excessTo, $this->consents->of($company, $context));
        } catch (InvoiceNotFound $absent) {
            throw new NotFoundHttpException('No such invoice.', $absent);
        } catch (InvoiceNotDraft $conflict) {
            throw DomainRule::conflict(DomainRule::WHOLE_REQUEST, $conflict->getMessage(), $conflict->reason, $conflict->params, $conflict);
        } catch (NoNumberingSeries|InvalidNumbering|InvoiceNumberTaken $conflict) {
            // taken-conflict: a number taken while it is given out is the act's refusal, no field the person typed holds it.
            throw new ConflictHttpException($conflict->getMessage(), $conflict);
        } catch (InvalidInvoice $refused) {
            throw DomainRule::refused($refused->field, $refused->getMessage(), $refused->reason ?? 'invalid_value', $refused->params, $refused);
        } catch (ShortOfStock $short) {
            throw DomainRule::shortOfStock($short);
        } catch (LinesRefused $refused) {
            throw DomainRule::linesRefused($refused);
        } catch (MentionDatumMissing $missing) {
            // On the setting to give, as a refused field is: the screen names it from that path alone.
            throw DomainRule::refused($missing->datum, $missing->getMessage(), 'missing_mention', previous: $missing);
        } catch (PartyIdentityMissing $unnamed) {
            // On `seller_identity` or `customer_identity`: the screen says which form to complete from that path.
            throw DomainRule::refused($unnamed->party.'_identity', $unnamed->getMessage(), \sprintf('missing_%s_identity', $unnamed->party), previous: $unnamed);
        }

        return $this->view->of($company, $invoice, $this->guard->may($company, ProductPermission::COST_READ));
    }
}
