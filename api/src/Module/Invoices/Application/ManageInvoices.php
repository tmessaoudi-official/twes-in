<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Application;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Fiscal\Application\Basis\TaxBases;
use App\Fiscal\Application\Preset\FiscalPresets;
use App\Fiscal\Application\Regime\ExcludedTaxFamilies;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Calculation\SectionedTotals;
use App\Fiscal\Domain\Calculation\TaxBasis;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Repository\TaxComponentRepository;
use App\Fiscal\Domain\Repository\UnitRepository;
use App\Fiscal\Domain\ValueObject\TaxKind;
use App\Module\Customers\Domain\Model\Customer;
use App\Module\Customers\Domain\Repository\CustomerRepository;
use App\Module\Invoices\Application\Deposit\DepositDeductions;
use App\Module\Invoices\Application\Receiver\InvoiceReceiverSettings;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Domain\Exception\InvoiceNotDraft;
use App\Module\Invoices\Domain\Exception\InvoiceTransitionRefused;
use App\Module\Invoices\Domain\Model\Invoice;
use App\Module\Invoices\Domain\Model\InvoiceLine;
use App\Module\Invoices\Domain\Repository\InvoiceRepository;
use App\Module\Invoices\Domain\Service\GoodsStillOut;
use App\Module\Invoices\Domain\ValueObject\InvoiceHeader;
use App\Module\Invoices\Domain\ValueObject\InvoiceLineDetails;
use App\Module\Invoices\Domain\ValueObject\InvoiceSearch;
use App\Module\Invoices\Domain\ValueObject\InvoiceStatus;
use App\Module\Invoices\Domain\ValueObject\InvoiceType;
use App\Module\Products\Domain\Repository\ProductRepository;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\ListLimits;
use App\Shared\Application\Receivers\ChooseReceiver;
use App\Shared\Application\Receivers\ReceiverChoice;
use App\Shared\Application\RecordChanged;
use App\Shared\Application\RecordVersions;
use App\Shared\Application\Transactions;
use App\Shared\Domain\Service\TypedText;
use App\Shared\Domain\ValueObject\Page;
use App\Shared\Domain\ValueObject\PageRequest;
use App\Shared\Domain\ValueObject\ReceiverRule;
use App\Shared\Domain\ValueObject\Refusal;
use App\Tenancy\Domain\Model\Company;
use App\Tenancy\Domain\Model\Establishment;
use App\Tenancy\Domain\Repository\EstablishmentRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A company's invoices while they are drafts. An invoice goes to one of the company's active customers from one of its
 * establishments; a line sells one of its active products or states what it is, in an active unit, with active line
 * taxes the customer's regime charges; the document carries active fixed charges and withholdings the regime charges,
 * by default the company's own and the customer's. A customer, product, unit or tax retired since stays with the draft
 * that already names it. A line invoices a delivery note line only when its draft already did: such a draft starts from
 * delivery notes. The document must total. Audited with the names of the fields a revision changed, never their values.
 */
final readonly class ManageInvoices implements DeclaresAuditActions
{
    public const string ENTITY_TYPE = 'invoice';
    public const string CREATED = 'invoice.created';
    public const string REVISED = 'invoice.revised';
    public const string CANCELLED = 'invoice.cancelled';

    public function __construct(
        private InvoiceRepository $invoices,
        private Transactions $transactions,
        private CustomerRepository $customers,
        private ProductRepository $products,
        private UnitRepository $units,
        private TaxComponentRepository $taxes,
        private EstablishmentRepository $establishments,
        private InvoiceTotals $totals,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private InvoiceLinePrices $linePrices,
        private ExcludedTaxFamilies $excluded,
        private DeliveryNoteRoom $noteRoom,
        private DepositDeductions $deductions,
        private FiscalPresets $presets,
        private RecordVersions $versions,
        private ListLimits $limits,
        private ChooseReceiver $receivers,
        private ReadSetting $settings,
        private GoodsAlreadyOut $goodsOut,
        private TaxBases $bases,
    ) {
    }

    /** @return list<Invoice> */
    public function list(Company $company): array
    {
        return $this->invoices->ofCompany($company->getId());
    }

    /**
     * One page of the company's invoices and credit notes, as the list asked for them.
     *
     * @return Page<Invoice>
     */
    public function search(Company $company, InvoiceSearch $search, PageRequest $page): Page
    {
        return $this->invoices->search($company->getId(), $this->findingShownNames($company, $search), $page);
    }

    /** Words find a document by its customer's name today as well as by the one it kept: a draft keeps none, and a customer renamed or merged since goes by another. */
    private function findingShownNames(Company $company, InvoiceSearch $search): InvoiceSearch
    {
        return $search->withCustomersNamed($this->customers->idsShownAs($company->getId(), $search->text ?? ''));
    }

    /**
     * What each status chip of the list would show under the search (docs/SPEC.md § 7, 2026-09-26), overdue on the
     * company's own day.
     *
     * @return array{all: int, statuses: array<string, int>}
     */
    public function statusCounts(Company $company, InvoiceSearch $search): array
    {
        return $this->invoices->statusCounts($company->getId(), $this->findingShownNames($company, $search), $this->clock->now()->setTimezone(new \DateTimeZone($company->getTimezone()))->setTime(0, 0));
    }

    /** @throws InvoiceNotFound */
    public function get(Company $company, Uuid $id): Invoice
    {
        return $this->invoices->ofIdInCompany($id, $company->getId()) ?? throw new InvoiceNotFound();
    }

    /**
     * A draft written from lines already written holds no more than a request may hand in, so every later save of it is
     * accepted; what a request hands in is refused before it is read (`ListLimit`).
     *
     * @throws InvalidInvoice
     */
    private function checkLineCount(Invoice $invoice): void
    {
        $most = $this->limits->most(ListLimits::DOCUMENT_LINES);
        if (\count($invoice->getLines()) > $most) {
            throw new InvalidInvoice('lines', \sprintf('A document holds at most %d lines.', $most), 'too_many_entries');
        }
    }

    /** Held until the transaction ends and read as it stands: a draft check on it cannot be overtaken by another request. */
    private function locked(Company $company, Uuid $id): Invoice
    {
        return $this->invoices->lockedOfIdInCompany($id, $company->getId()) ?? throw new InvoiceNotFound();
    }

    /** @throws InvalidInvoice */
    public function create(Company $company, InvoiceInput $input, ?Uuid $actorUserId): Invoice
    {
        return $this->transactions->run(function () use ($company, $input, $actorUserId): Invoice {
            $basis = $this->bases->ofCompany($company);
            [$establishment, $customer, $lines, $documentTaxes] = $this->checked($company, $input, null, true, $basis);
            $header = $this->received($company, $customer, $input, null, $actorUserId);
            $invoice = Invoice::create($company, $establishment, $customer, $header, $lines, $documentTaxes, $this->clock->now(), taxBasis: $basis);
            $this->totals->checked($invoice);
            $this->invoices->save($invoice);
            $this->record($company, $invoice->getId(), self::CREATED, [], $actorUserId);

            return $invoice;
        });
    }

    /**
     * A draft of lines already written, such as a delivery note's (docs/SPEC.md § 7, 2026-09-14) or a quote's: its
     * document taxes are those a draft leaving them out has, and it is audited as created with what it was drafted from.
     * A quote's names it, and its deposit invoices say so. Its prices are on the basis of what they were copied from.
     *
     * @param list<InvoiceLineDetails> $lines
     * @param array<string, mixed>     $origin
     *
     * @throws InvalidInvoice
     */
    public function createFromLines(Company $company, Establishment $establishment, Customer $customer, InvoiceHeader $header, array $lines, array $origin, ?Uuid $actorUserId, ?Uuid $quoteId = null, bool $deposit = false, TaxBasis $taxBasis = TaxBasis::Exclusive): Invoice
    {
        // What stayed with a customer merged into another, a delivered note or an accepted quote, is invoiced to the customer kept.
        $customer = $customer->standingFor();

        return $this->transactions->run(function () use ($company, $establishment, $customer, $header, $lines, $origin, $actorUserId, $quoteId, $deposit, $taxBasis): Invoice {
            $invoice = Invoice::create($company, $establishment, $customer, $header, $lines, $this->documentTaxes($company, $customer, null, [], []), $this->clock->now(), $quoteId, $deposit, $taxBasis);
            $this->checkLineCount($invoice);
            $this->totals->checked($invoice);
            $this->invoices->save($invoice);
            $this->record($company, $invoice->getId(), self::CREATED, $origin, $actorUserId);

            return $invoice;
        });
    }

    /**
     * Lines added to a draft after its own, audited as a revision of its lines with what they came from. A document's
     * prices are all net or all tax included, so lines priced on the other basis are refused.
     *
     * @param list<InvoiceLineDetails> $lines
     * @param array<string, mixed>     $origin
     *
     * @throws InvoiceNotFound
     * @throws InvoiceNotDraft
     * @throws InvalidInvoice
     */
    public function appendLines(Company $company, Uuid $id, array $lines, array $origin, ?Uuid $actorUserId, TaxBasis $taxBasis = TaxBasis::Exclusive): Invoice
    {
        return $this->transactions->run(function () use ($company, $id, $lines, $origin, $actorUserId, $taxBasis): Invoice {
            $invoice = $this->locked($company, $id);
            if ($taxBasis !== $invoice->getTaxBasis()) {
                throw new InvalidInvoice('lines', 'Lines priced net of tax and lines priced tax included are never on one document.', 'tax_basis_differs');
            }
            $invoice->addLines($lines, $this->clock->now());
            $this->checkLineCount($invoice);
            $this->totals->checked($invoice);
            $this->invoices->save($invoice);
            $this->record($company, $invoice->getId(), self::REVISED, ['fields' => ['lines'], ...$origin], $actorUserId);

            return $invoice;
        });
    }

    /**
     * A copy of a document as a new draft; the answer is the copy, which is where the person continues.
     *
     * @throws InvoiceNotFound
     * @throws InvoiceTransitionRefused
     * @throws InvalidInvoice
     */
    public function duplicate(Company $company, Uuid $invoiceId, ?Uuid $actorUserId): Invoice
    {
        return $this->transactions->run(function () use ($company, $invoiceId, $actorUserId): Invoice {
            $original = $this->get($company, $invoiceId);
            $copy = Invoice::duplicateOf($original, $this->clock->now(), $this->goodsOut->since($original), $this->leftOnItsNotes($company, $original), $this->totals->scaleOf($original));
            $this->totals->checked($copy);
            $this->invoices->save($copy);
            $this->record($company, $copy->getId(), self::CREATED, ['duplicateOfInvoiceId' => $invoiceId->toRfc4122()], $actorUserId);

            return $copy;
        });
    }

    /**
     * What an invoice credited whole, or a draft given up, leaves its copy to bill of the delivery notes it billed, their
     * notes held until the transaction ends: billed through the note again, the same goods are offered to no other invoice beside the copy.
     *
     * @return array<string, string> by delivery note line id
     */
    private function leftOnItsNotes(Company $company, Invoice $original): array
    {
        if (InvoiceStatus::Cancelled !== $original->getStatus() && !($original->getStatus()->isIssued() && $original->isCreditedWhole())) {
            return [];
        }
        $sources = array_values(array_filter(\array_map(static fn (InvoiceLine $line): ?Uuid => $line->getSourceDeliveryNoteLineId(), $original->getLines())));

        return $this->noteRoom->left($company->getId(), null, $sources, true)[1];
    }

    /**
     * A copy of a document as a new draft made by the worker for a recurring invoice, audited as created with where it
     * came from and by no one.
     *
     * @param array<string, mixed> $origin
     *
     * @throws InvoiceNotFound
     * @throws InvoiceTransitionRefused
     * @throws InvalidInvoice
     */
    public function draftFromModel(Company $company, Uuid $modelInvoiceId, array $origin): Invoice
    {
        return $this->transactions->run(function () use ($company, $modelInvoiceId, $origin): Invoice {
            // Each invoice of a schedule is a delivery of its own: whatever became of its model, its goods leave with it.
            $copy = Invoice::duplicateOf($this->get($company, $modelInvoiceId), $this->clock->now());
            $this->totals->checked($copy);
            $this->invoices->save($copy);
            $this->record($company, $copy->getId(), self::CREATED, $origin, null);

            return $copy;
        });
    }

    /**
     * A credit note drafted from an issued invoice (docs/SPEC.md § 7, 2026-09-14), stating why (2026-09-24 22:51), audited
     * as created with the invoice it corrects. Its goods start as coming back to stock where the company chose so
     * (CreditNoteSettings).
     *
     * @throws InvoiceNotFound
     * @throws InvoiceTransitionRefused when the document is not an issued invoice
     * @throws InvalidInvoice
     */
    public function draftCreditNote(Company $company, Uuid $invoiceId, string $reason, ?Uuid $actorUserId): Invoice
    {
        return $this->transactions->run(function () use ($company, $invoiceId, $reason, $actorUserId): Invoice {
            $goodsReturned = true === $this->settings->value(new SettingContext($company), CreditNoteSettings::RETURNED_BY_DEFAULT);
            $credit = Invoice::creditNoteFor($this->get($company, $invoiceId), $reason, $this->clock->now(), $goodsReturned);
            $this->totals->settleLineDiscounts($credit);
            $this->totals->checked($credit);
            $this->invoices->save($credit);
            $this->record($company, $credit->getId(), self::CREATED, ['correctsInvoiceId' => $invoiceId->toRfc4122()], $actorUserId);

            return $credit;
        });
    }

    /**
     * `$version` is the one the editor opened; a save over a later one is refused before anything is changed.
     *
     * @throws InvoiceNotFound
     * @throws InvoiceNotDraft
     * @throws InvalidInvoice
     * @throws RecordChanged
     */
    public function revise(Company $company, Uuid $id, InvoiceInput $input, ?Uuid $actorUserId, ?int $version = null): Invoice
    {
        return $this->transactions->run(function () use ($company, $id, $input, $actorUserId, $version): Invoice {
            $invoice = $this->locked($company, $id);
            // A document past its draft says so before any version: a resend of what the screen held is told the state it stands in, never a save since.
            $invoice->assertDraft('changes');
            if (null !== $version) {
                $this->versions->expect($invoice, $version);
            }
            [$establishment, $customer, $lines, $documentTaxes] = $this->checked($company, $input, $invoice, true, $invoice->getTaxBasis());
            $header = $this->received($company, $customer, $input, $invoice, $actorUserId);
            $changed = $invoice->revise($establishment, $customer, $header, $lines, $documentTaxes, $this->clock->now());
            if ([] !== $changed) {
                $this->totals->checked($invoice);
                $this->invoices->save($invoice);
                $this->record($company, $invoice->getId(), self::REVISED, ['fields' => $changed], $actorUserId);
            }

            return $invoice;
        });
    }

    /**
     * The figures a new invoice, or the draft `$id` revised, would have, from what a save would send: checked as the
     * save checks it, worked out by the calculator that saves them, and kept nowhere. Nothing is locked, written or
     * audited.
     *
     * @throws InvoiceNotFound
     * @throws InvoiceNotDraft
     * @throws InvalidInvoice
     */
    public function preview(Company $company, InvoiceInput $input, ?Uuid $id): SectionedTotals
    {
        $current = null === $id ? null : $this->get($company, $id);
        $current?->assertDraft('changes');
        $basis = $current?->getTaxBasis() ?? $this->bases->ofCompany($company);
        [$establishment, $customer, $lines, $documentTaxes, $sentAt] = $this->checked($company, $input, $current, false, $basis);
        // Refused as a save would refuse it, without adding the name typed to the customer's contacts.
        $choice = $input->receivedBy;
        $header = $this->received($company, $customer, new InvoiceInput($input->customerId, $input->establishmentId, $input->header, $input->lines, $input->documentTaxComponentIds, null === $choice ? null : new ReceiverChoice($choice->contactId, $choice->name)), $current, null);
        $draft = null === $current
            ? Invoice::create($company, $establishment, $customer, $header, $lines, $documentTaxes, $this->clock->now(), taxBasis: $basis)
            : $current->previewOf($establishment, $customer, $header, $lines, $documentTaxes, $this->clock->now());

        $kept = null === $current ? array_keys($lines) : $current->linesSentFrom($lines);
        $sentFrom = \array_map(static fn (?int $index): ?int => null === $index ? null : $sentAt[$index], $kept);

        return new SectionedTotals($this->totals->checked($draft), \array_map(static fn (InvoiceLine $line): ?string => $line->getSection(), $draft->getLines()), $this->totals->chargesLeftOut($draft), $sentFrom);
    }

    /**
     * @throws InvoiceNotFound
     * @throws InvoiceTransitionRefused
     */
    public function cancel(Company $company, Uuid $id, ?Uuid $actorUserId): Invoice
    {
        return $this->transactions->run(function () use ($company, $id, $actorUserId): Invoice {
            $invoice = $this->locked($company, $id);
            $invoice->cancel($this->clock->now(), $this->totals->pointOf($invoice), $this->totals->figures($invoice));
            $this->invoices->save($invoice);
            $this->record($company, $invoice->getId(), self::CANCELLED, [], $actorUserId);

            return $invoice;
        });
    }

    /**
     * The header naming whoever the person chose to receive the goods: as the draft copied them when sent back as read,
     * whatever the contact is called since; else a contact's name copied now, or the name typed, added to the customer's
     * contacts when asked. Where the customer's invoices name nobody, naming someone is refused, and nobody is added;
     * where they must name someone, it is the issue that asks.
     *
     * @throws InvalidInvoice
     */
    private function received(Company $company, Customer $customer, InvoiceInput $input, ?Invoice $current, ?Uuid $actorUserId): InvoiceHeader
    {
        $choice = $input->receivedBy;
        $kept = null !== $current && $current->getCustomer()->getId()->equals($customer->getId()) ? $current->getHeader()->receivedBy : null;
        if (null !== $kept && null !== $choice && $choice->names($kept)) {
            return $input->header->withReceiver($kept);
        }
        $rule = InvoiceReceiverSettings::ruleFor($this->settings, $customer);
        if (ReceiverRule::Off === $rule && null !== $choice) {
            $choice = new ReceiverChoice($choice->contactId, $choice->name);
        }
        $receiver = $this->receivers->receiver($company, $customer->getId(), $choice, $actorUserId);
        if ($receiver instanceof Refusal) {
            throw new InvalidInvoice('receivedBy', $receiver->message, $receiver->reason, $receiver->params);
        }
        $refused = ReceiverRule::Off === $rule ? $rule->refusal($receiver) : null;
        if (null !== $refused) {
            throw new InvalidInvoice('receivedBy', $refused->message, $refused->reason, $refused->params);
        }

        return $input->header->withReceiver($receiver);
    }

    /**
     * What the input names, found in the company and checked; what the invoice already names is kept even retired. Last,
     * where each line was sent from among the input's: a deposit's lines are written again together where it is first
     * named, each from the row sent in its place, and one the rows sent cannot be tied to from none.
     *
     * @param bool $held whether the delivery notes it takes from are held, for a write; a preview only reads them
     *
     * @return array{Establishment, Customer, list<InvoiceLineDetails>, list<TaxComponent>, list<int|null>}
     */
    private function checked(Company $company, InvoiceInput $input, ?Invoice $current, bool $held, TaxBasis $basis): array
    {
        if (null !== $input->header->operationCategory && !$this->presets->get($company->getFiscalPreset())->invoiceFields->operationCategory) {
            throw new InvalidInvoice('operationCategory', 'This company\'s invoices state no category of operations: its country\'s law asks for none.', 'no_operation_category');
        }
        $customer = $this->customers->ofIdInCompany($input->customerId, $company->getId())
            ?? throw new InvalidInvoice('customerId', 'No customer of this company has this id.', 'unknown_choice');
        if (!$customer->isActive() && !(null !== $current && $current->getCustomer()->getId()->equals($customer->getId()))) {
            throw new InvalidInvoice('customerId', $customer->whySwitchedOff(), ...$customer->switchedOffReason());
        }
        // One the invoice already keeps stays, its customer's regime changed since or not.
        $attestation = $input->header->purchaseAttestation;
        if (null !== $attestation && !$attestation->equals($current?->getHeader()->purchaseAttestation)
            && !$this->presets->get($company->getFiscalPreset())->asksPurchaseAttestation($customer->getTaxRegime()->getCode())) {
            throw new InvalidInvoice('purchaseAttestationNumber', 'This customer\'s regime asks for no purchase attestation.', 'no_purchase_attestation');
        }

        if (null === $input->establishmentId) {
            $establishment = array_find($this->establishments->ofCompany($company->getId()), static fn (Establishment $e): bool => $e->isDefault())
                ?? throw new \LogicException('A company always has a default establishment.');
        } else {
            $establishment = $this->establishments->ofIdInCompany($input->establishmentId, $company->getId())
                ?? throw new InvalidInvoice('establishmentId', 'No establishment of this company has this id.', 'unknown_choice');
            if (!$establishment->mayBeNamed($current?->getEstablishment())) {
                throw new InvalidInvoice('establishmentId', $establishment->whySwitchedOff(), ...$establishment->switchedOffReason());
            }
        }

        if (null !== $current && InvoiceType::Invoice === $current->getType()) {
            $this->withinTheirNotes($company, $current, $input->lines, $held);
        }

        $kept = self::named($current);
        $lines = [];
        $sentFrom = [];
        $givenBack = [];
        $language = null;
        // A deposit's lines are written again from it; the title each was sent with, and where, is read first.
        $titles = [];
        foreach ($input->lines as $index => $line) {
            if (null !== $line->deductsInvoiceId) {
                $titles[$line->deductsInvoiceId->toRfc4122()][] = [$index, $line->section];
            }
        }
        foreach ($input->lines as $index => $line) {
            try {
                if (null === $line->deductsInvoiceId) {
                    $lines[] = $this->line($company, $customer, $line, $kept, $basis);
                    $sentFrom[] = $index;
                    continue;
                }
                // One line naming a deposit stands for all of it, written again from the deposit.
                if (isset($givenBack[$line->deductsInvoiceId->toRfc4122()])) {
                    continue;
                }
                $givenBack[$line->deductsInvoiceId->toRfc4122()] = true;
                if (null !== $current && InvoiceType::CreditNote === $current->getType()) {
                    $deposit = $this->keptOnACreditNote($current, $line->deductsInvoiceId);
                } else {
                    $language ??= $this->deductions->language($company, $customer);
                    $deposit = $this->deductions->linesGivingBack($company, $line->deductsInvoiceId, $current, $language);
                }
            } catch (InvalidInvoice $refused) {
                throw $refused->within("lines[$index]");
            }
            // Outside the line's own refusals: a title refused names the line it was sent on.
            foreach (self::depositTitles($titles[$line->deductsInvoiceId->toRfc4122()], $deposit, $current?->linesGivingBack($line->deductsInvoiceId) ?? []) as $position => [$at, $title]) {
                try {
                    $lines[] = $deposit[$position]->opening($title);
                    $sentFrom[] = \in_array($at, $sentFrom, true) ? null : $at;
                } catch (InvalidInvoice $refused) {
                    throw $refused->within("lines[$at]");
                }
            }
        }

        // A credit note's line gives back its share of the discount of the invoice line it names, whatever was typed.
        if (null !== $current && InvoiceType::CreditNote === $current->getType()) {
            $amounts = $this->totals->lineDiscountsGivenBack($current, \array_map(static fn (InvoiceLineDetails $line): array => [$line->creditedLineId, $line->quantity, $line->unitPriceNet], $lines));
            $lines = \array_map(static fn (int $position, InvoiceLineDetails $line): InvoiceLineDetails => isset($amounts[$position]) ? $line->givingBack($amounts[$position]) : $line, array_keys($lines), $lines);
        }

        return [$establishment, $customer, $lines, $this->documentTaxes($company, $customer, $input->documentTaxComponentIds, $kept['documentTaxes'], $kept['chargedBefore']), $sentFrom];
    }

    /**
     * The title each line written again from a deposit opens, with the input line it came from. Sent one line for one,
     * each takes the title sent in its place. Sent otherwise, a row having been taken off or the deposit just named,
     * a title can no longer be tied to a line: the document keeps the titles it holds, and a deposit it did not give
     * back yet opens the first title sent on its first line.
     *
     * @param non-empty-list<array{int, string|null}> $sent    each input line naming the deposit: its position and title
     * @param list<InvoiceLineDetails>                $deposit the deposit's lines, written again
     * @param list<InvoiceLineDetails>                $held    what the document held of the deposit before this change
     *
     * @return list<array{int, string|null}>
     */
    private static function depositTitles(array $sent, array $deposit, array $held): array
    {
        $first = $sent[0][0];
        if (\count($sent) === \count($deposit)) {
            return $sent;
        }
        if ([] !== $held) {
            return \array_map(static fn (int $position): array => [$first, $held[$position]->section ?? null], array_keys($deposit));
        }

        return \array_map(static fn (int $position): array => [$first, 0 === $position ? $sent[0][1] : null], array_keys($deposit));
    }

    /**
     * A credit note reverses what its invoice gave back of a deposit, and gives back nothing else. Read from the invoice,
     * not from the note: a note narrowed to part of the invoice holds no deposit line, and made whole again it gives the
     * deposit back as the invoice did.
     *
     * @return list<InvoiceLineDetails>
     *
     * @throws InvalidInvoice
     */
    private function keptOnACreditNote(Invoice $credit, Uuid $depositId): array
    {
        $lines = $credit->getCorrectedInvoice()?->linesGivingBack($depositId) ?? [];
        if ([] === $lines) {
            throw new InvalidInvoice('deductsInvoiceId', 'A credit note gives back only the deposits the invoice it corrects gave back.', 'deposit_not_given_back');
        }

        return $lines;
    }

    /**
     * A draft's line taken from a delivery note stays that line (docs/SPEC.md § 7, audit 2026-10-06 A-16): it keeps the
     * note line's product and invoices no more of it than the company's other invoices that are not cancelled leave.
     * Whether the draft carried the line at all is `line()`'s check, and a line named twice the domain's.
     *
     * @param list<InvoiceLineInput> $lines
     */
    private function withinTheirNotes(Company $company, Invoice $current, array $lines, bool $held): void
    {
        $this->noteRoom->assertWithin($company->getId(), $current, \array_map(static fn (InvoiceLineInput $line): array => ['source' => $line->sourceDeliveryNoteLineId, 'product' => $line->productId, 'quantity' => $line->quantity], $lines), $held);
    }

    /**
     * The most each of a draft invoice's lines taken from a delivery note may invoice, by delivery note line id, so a
     * screen caps it where the revision would (docs/SPEC.md § 7, audit 2026-10-06 A-16). Empty for anything else.
     *
     * @return array<string, string> decimal quantities, at the scale of a quantity
     */
    public function roomOnSources(Company $company, Invoice $invoice): array
    {
        if (InvoiceStatus::Draft !== $invoice->getStatus() || InvoiceType::Invoice !== $invoice->getType()) {
            return [];
        }

        return $this->noteRoom->left($company->getId(), $invoice, array_values(array_filter(\array_map(static fn (InvoiceLine $line): ?Uuid => $line->getSourceDeliveryNoteLineId(), $invoice->getLines()))))[1];
    }

    /** @param array{products: list<string>, units: list<string>, taxes: list<string>, documentTaxes: list<string>, sources: list<string>, chargedBefore: list<string>, leftWith: array<string, string>} $kept */
    private function line(Company $company, Customer $customer, InvoiceLineInput $line, array $kept, TaxBasis $basis): InvoiceLineDetails
    {
        if (null !== $line->sourceDeliveryNoteLineId && !\in_array($line->sourceDeliveryNoteLineId->toRfc4122(), $kept['sources'], true)) {
            throw new InvalidInvoice('sourceDeliveryNoteLineId', 'A line invoices a delivery note line only when its draft already did: an invoice of delivery notes is drafted from them.', 'source_note_line_not_drafted');
        }

        $product = null;
        if (null !== $line->productId) {
            $product = $this->products->ofIdInCompany($line->productId, $company->getId())
                ?? throw new InvalidInvoice('productId', 'No product of this company has this id.', 'unknown_choice');
            if (!$product->isActive() && !\in_array($product->getId()->toRfc4122(), $kept['products'], true)) {
                throw new InvalidInvoice('productId', $product->whySwitchedOff(), ...$product->switchedOffReason());
            }
        }

        $unitId = $line->unitId ?? $product?->getUnit()->getId() ?? throw new InvalidInvoice('unitId', 'A line without a product names its unit.', 'value_required');
        $unit = $this->units->ofIdInCompany($unitId, $company->getId()) ?? throw new InvalidInvoice('unitId', 'No unit of this company has this id.', 'unknown_choice');
        if (!$unit->isActive() && !\in_array($unit->getId()->toRfc4122(), $kept['units'], true)) {
            throw new InvalidInvoice('unitId', \sprintf('The unit %s is retired.', $unit->getCode()), 'unknown_choice');
        }

        // What was found out already is so of one product counted in one unit: a line changed for another leaves for itself.
        if (null !== $line->leftWithLineId && ($kept['leftWith'][$line->leftWithLineId->toRfc4122()] ?? null) !== (null === $product ? null : GoodsStillOut::key($product, $unit))) {
            throw new InvalidInvoice('leftWithLineId', 'A line says its goods left with an earlier invoice only where its draft already did, for the same product in the same unit.', 'left_with_not_drafted');
        }

        if (null === $line->unitPriceNet && null !== $product && TaxBasis::Inclusive === $basis) {
            throw new InvalidInvoice('unitPriceNet', 'A product\'s price is kept net of tax: on a document typed tax included, its line states its price.', 'price_typed_tax_included');
        }
        // A product line sent without a price starts where the screen would have started it: the customer's list price.
        $price = $line->unitPriceNet
            ?? (null === $product ? null : $this->linePrices->startingPrice($product, $customer->getId(), $line->quantity))
            ?? throw new InvalidInvoice('unitPriceNet', 'A line without a product states its price.', 'value_required');
        $description = null === $line->description || '' === TypedText::trimmed($line->description) ? ($product?->getDetails()->name ?? '') : $line->description;

        return new InvoiceLineDetails($product, $description, $line->quantity, $unit, $price, $line->discountRate, $this->lineTaxes($company, $customer, $line, $product?->getDefaultTaxComponentIds(), $kept['taxes'], $kept['chargedBefore']), $line->sourceDeliveryNoteLineId, $line->lotCode, $line->returned, discountAmount: $line->discountAmount, section: $line->section, creditedLineId: $line->creditedLineId, leftWithLineId: $line->leftWithLineId, alreadyOut: $line->alreadyOut);
    }

    /**
     * The taxes a line states, each checked; or, when it states none, its product's default line taxes (a line with no
     * product, the company's) that its customer's regime charges and the company still has active.
     *
     * @param list<string>|null $productDefaults
     * @param list<string>      $kept
     * @param list<string>      $chargedBefore
     *
     * @return list<TaxComponent>
     */
    private function lineTaxes(Company $company, Customer $customer, InvoiceLineInput $line, ?array $productDefaults, array $kept, array $chargedBefore): array
    {
        if (null === $line->taxComponentIds) {
            return $this->chargeable($company, $customer, $productDefaults ?? $this->defaultLineTaxIds($company), TaxKind::PercentageLine);
        }

        return $this->stated($company, $customer, $line->taxComponentIds, $kept, $chargedBefore, 'taxComponentIds');
    }

    /**
     * What a line naming no product is charged when it states no taxes: the company's default percentage taxes, the VAT
     * a counter sale would carry, which the customer's regime then still filters. A line that states none at all, an
     * empty list, keeps meaning no tax.
     *
     * @return list<string>
     */
    private function defaultLineTaxIds(Company $company): array
    {
        return array_values(\array_map(
            static fn (TaxComponent $tax): string => $tax->getId()->toRfc4122(),
            array_filter($this->taxes->ofCompany($company->getId()), static fn (TaxComponent $tax): bool => $tax->isLineDefault()),
        ));
    }

    /**
     * The document taxes an invoice states, each checked; or, when it states none, the company's active default fixed
     * charges and withholdings, then the customer's own, that its regime charges.
     *
     * @param list<Uuid>|null $stated
     * @param list<string>    $kept
     * @param list<string>    $chargedBefore
     *
     * @return list<TaxComponent>
     */
    private function documentTaxes(Company $company, Customer $customer, ?array $stated, array $kept, array $chargedBefore): array
    {
        if (null !== $stated) {
            return $this->stated($company, $customer, $stated, $kept, $chargedBefore, 'documentTaxComponentIds');
        }

        $companyDefaults = \array_map(
            static fn (TaxComponent $tax): string => $tax->getId()->toRfc4122(),
            array_filter($this->taxes->ofCompany($company->getId()), static fn (TaxComponent $tax): bool => $tax->isDefault()),
        );
        $defaults = [];
        foreach ([...$this->chargeable($company, $customer, array_values($companyDefaults), null), ...$this->chargeable($company, $customer, $customer->getDefaultTaxComponentIds(), null)] as $tax) {
            if (TaxKind::PercentageLine !== $tax->getKind()) {
                $defaults[$tax->getId()->toRfc4122()] ??= $tax;
            }
        }

        return array_values($defaults);
    }

    /**
     * The active taxes among the ids that the customer's regime and the company's own charge, of one kind when one is named.
     *
     * @param list<string> $ids
     *
     * @return list<TaxComponent>
     */
    private function chargeable(Company $company, Customer $customer, array $ids, ?TaxKind $kind): array
    {
        $excluded = $this->excluded->of($company, $customer->getTaxRegime());
        $taxes = \array_map(fn (string $id): ?TaxComponent => $this->taxes->ofIdInCompany(Uuid::fromString($id), $company->getId()), $ids);

        return array_values(array_filter($taxes, static fn (?TaxComponent $tax): bool => null !== $tax
            && $tax->isActive()
            && (null === $kind || $kind === $tax->getKind())
            && !\in_array($tax->getFamily(), $excluded, true)));
    }

    /**
     * @param list<Uuid>   $ids
     * @param list<string> $kept          retired taxes the draft already carries, which it may keep
     * @param list<string> $chargedBefore what a credit note's invoice charged, which its regimes no longer decide
     *
     * @return list<TaxComponent>
     */
    private function stated(Company $company, Customer $customer, array $ids, array $kept, array $chargedBefore, string $field): array
    {
        $taxes = [];
        foreach ($ids as $taxId) {
            $tax = $this->taxes->ofIdInCompany($taxId, $company->getId())
                ?? throw new InvalidInvoice($field, \sprintf('No tax of this company has the id %s.', $taxId->toRfc4122()), 'unknown_tax');
            if (!$tax->isActive() && !\in_array($taxId->toRfc4122(), $kept, true)) {
                throw new InvalidInvoice($field, \sprintf('The tax %s is retired.', $tax->getCode()), 'unknown_tax');
            }
            // A credit note gives back what its invoice charged, under the regimes it was issued in.
            $leftOutBy = \in_array($taxId->toRfc4122(), $chargedBefore, true) ? null : $this->excluded->regimeLeavingOut($company, $customer->getTaxRegime(), $tax->getFamily());
            if (null !== $leftOutBy) {
                throw new InvalidInvoice($field, \sprintf('The %s regime does not charge %s.', $leftOutBy, $tax->getCode()), 'regime_excludes_tax', ['tax' => $tax->getCode()]);
            }
            $taxes[] = $tax;
        }

        return $taxes;
    }

    /**
     * The products, units, line taxes, document taxes and delivery note lines a draft already names, by id, and for a
     * credit note the taxes its invoice charged.
     *
     * @return array{products: list<string>, units: list<string>, taxes: list<string>, documentTaxes: list<string>, sources: list<string>, chargedBefore: list<string>, leftWith: array<string, string>}
     */
    private static function named(?Invoice $invoice): array
    {
        $named = ['products' => [], 'units' => [], 'taxes' => [], 'documentTaxes' => [], 'sources' => [], 'chargedBefore' => $invoice?->getCorrectedInvoice()?->chargedTaxIds() ?? [], 'leftWith' => []];
        foreach ($invoice?->getLines() ?? [] as $line) {
            $product = $line->getProduct();
            if (null !== $product) {
                $named['products'][] = $product->getId()->toRfc4122();
                $leftWith = $line->getLeftWithLineId();
                if (null !== $leftWith) {
                    $named['leftWith'][$leftWith->toRfc4122()] = GoodsStillOut::key($product, $line->getUnit());
                }
            }
            $named['units'][] = $line->getUnit()->getId()->toRfc4122();
            $source = $line->getSourceDeliveryNoteLineId();
            if (null !== $source) {
                $named['sources'][] = $source->toRfc4122();
            }
            foreach ($line->getTaxes() as $tax) {
                $named['taxes'][] = $tax->getTaxComponent()->getId()->toRfc4122();
            }
        }
        foreach ($invoice?->getDocumentTaxes() ?? [] as $tax) {
            $named['documentTaxes'][] = $tax->getTaxComponent()->getId()->toRfc4122();
        }

        return $named;
    }

    /** @param array<string, mixed> $changes */
    private function record(Company $company, Uuid $invoiceId, string $action, array $changes, ?Uuid $actorUserId): void
    {
        $this->audit->record(new AuditEntry(self::ENTITY_TYPE, $invoiceId, $action, $actorUserId, $changes, $company->getId()));
    }

    public function auditActions(): array
    {
        return [
            self::CANCELLED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::CREATED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
            self::REVISED => new Recorded(self::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
