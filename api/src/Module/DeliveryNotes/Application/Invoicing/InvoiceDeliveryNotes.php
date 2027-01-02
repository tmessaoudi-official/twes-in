<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Application\Invoicing;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Module\DeliveryNotes\Application\AskedQuantity;
use App\Module\DeliveryNotes\Application\DeliveryNoteNotFound;
use App\Module\DeliveryNotes\Application\ManageDeliveryNotes;
use App\Module\DeliveryNotes\Application\Quotes\QuoteDiscounts;
use App\Module\DeliveryNotes\Domain\Exception\DeliveryNoteTransitionRefused;
use App\Module\DeliveryNotes\Domain\Exception\InvalidDeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNoteLineTax;
use App\Module\DeliveryNotes\Domain\Repository\DeliveryNoteRepository;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteStatus;
use App\Module\Invoices\Application\InvoiceNotFound;
use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Module\Invoices\Domain\Exception\InvoiceNotDraft;
use App\Module\Products\Domain\Service\LotCode;
use App\Shared\Application\ListLimits;
use App\Shared\Application\Transactions;
use App\Tenancy\Domain\Model\Company;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Delivery notes and the invoices they end on. An invoice is drafted from validated or
 * delivered notes of one customer and one establishment, whose rows are held meanwhile, so that what
 * one invoice takes of a note no other does. A customer merged into another is the customer kept here: its notes go on the kept
 * customer's invoice. The notes turn invoiced once that invoice is issued, so a draft cancelled on the way
 * strands none, and read as before once that invoice is credited whole. Invoices know delivery notes only by the ids of their lines; this is the one place the two meet.
 */
final readonly class InvoiceDeliveryNotes implements DeclaresAuditActions
{
    public const string INVOICED = 'delivery_note.invoiced';
    public const string INVOICE_CREDITED = 'delivery_note.invoice_credited';
    private const string NOT_AN_INVOICE = 'Delivery notes are added to an invoice, never to a credit note or a deposit invoice.';

    public function __construct(
        private DeliveryNoteRepository $notes,
        private InvoicedLines $invoiced,
        private InvoiceDrafts $invoicing,
        private Transactions $transactions,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private QuoteDiscounts $quoteDiscounts,
        private ListLimits $limits,
    ) {
    }

    /**
     * A draft invoice copying the notes' lines, in the order the notes were numbered, each naming the line it invoices,
     * with its taxes; supplied on the last delivery day the notes name, for the customer's reference they share.
     *
     * With no `$quantities` every line is invoiced for what is left of it; with them only the lines named are, each for
     * the quantity given. What is left of a line is its quantity less what the company's invoices that are not
     * cancelled, drafts included, already take, so a draft holds what it took.
     *
     * @param list<Uuid>                 $noteIds
     * @param array<string, string>|null $quantities by delivery note line id
     *
     * @return Uuid the draft's id
     *
     * @throws InvalidDeliveryNote           on `deliveryNoteIds`: none, one named twice, one that is not the company's,
     *                                       or notes of two customers or two establishments; on `quantities`: a line that
     *                                       is not one of the notes', or a quantity that is not above zero or is more than is left
     * @throws DeliveryNoteTransitionRefused when a note is not validated or delivered, or nothing is left to invoice on the notes
     * @throws InvalidInvoice                when what a note says no longer makes an invoice line
     */
    public function draftInvoice(Company $company, array $noteIds, ?Uuid $actorUserId, ?array $quantities = null): Uuid
    {
        if ([] === $noteIds) {
            throw new InvalidDeliveryNote('deliveryNoteIds', 'An invoice is drafted from at least one delivery note.', 'value_required');
        }
        $named = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $noteIds);
        if (\count(array_unique($named)) !== \count($named)) {
            throw new InvalidDeliveryNote('deliveryNoteIds', 'Each delivery note is named once.', 'named_twice');
        }

        return $this->transactions->run(function () use ($company, $noteIds, $named, $actorUserId, $quantities): Uuid {
            [$notes, $lines, $header] = $this->plan($company, $noteIds, $named, $quantities);

            return $this->invoicing->createFromLines($company, $notes[0]->getEstablishment(), $notes[0]->getCustomer(), $header, $lines, ['deliveryNoteIds' => \array_map(static fn (DeliveryNote $note): string => $note->getId()->toRfc4122(), $notes)], $actorUserId);
        });
    }

    /**
     * One draft invoice for each customer, establishment and way of pricing (net or tax included) the notes name, as `draftInvoice` drafts one, in the order of
     * each one's first note, all in one transaction: a note one draft refuses refuses them all. A company invoicing the
     * first party alone (`$eachParty` false) refuses notes of two customers or two establishments, as `draftInvoice` does.
     *
     * @param list<Uuid> $noteIds
     *
     * @return list<Uuid> the drafts' ids
     *
     * @throws InvalidDeliveryNote           as `draftInvoice`
     * @throws DeliveryNoteTransitionRefused as `draftInvoice`
     * @throws InvalidInvoice                as `draftInvoice`
     */
    public function draftInvoices(Company $company, array $noteIds, ?Uuid $actorUserId, bool $eachParty): array
    {
        if ([] === $noteIds) {
            throw new InvalidDeliveryNote('deliveryNoteIds', 'An invoice is drafted from at least one delivery note.', 'value_required');
        }
        $named = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $noteIds);
        if (\count(array_unique($named)) !== \count($named)) {
            throw new InvalidDeliveryNote('deliveryNoteIds', 'Each delivery note is named once.', 'named_twice');
        }

        return $this->transactions->run(function () use ($company, $noteIds, $named, $actorUserId, $eachParty): array {
            $notes = self::inNumberOrder($this->notes->lockedOfIdsInCompany($noteIds, $company->getId()));
            self::allFound($notes, $named);
            $groups = [];
            foreach ($notes as $note) {
                $party = $eachParty ? $note->getCustomer()->standingFor()->getId()->toRfc4122().'|'.$note->getEstablishment()->getId()->toRfc4122().'|'.$note->getTaxBasis()->value : '';
                $groups[$party][] = $note->getId();
            }
            $drafts = [];
            foreach ($groups as $ids) {
                [$notes, $lines, $header] = $this->plan($company, $ids, \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids), null);
                $drafts[] = $this->invoicing->createFromLines($company, $notes[0]->getEstablishment(), $notes[0]->getCustomer(), $header, $lines, ['deliveryNoteIds' => \array_map(static fn (DeliveryNote $note): string => $note->getId()->toRfc4122(), $notes)], $actorUserId);
            }

            return $drafts;
        });
    }

    /**
     * The same notes' lines added after those a DRAFT invoice already has, instead of starting a new invoice:
     * the draft must be of the notes' customer and establishment, and what it already took of a line
     * counts as taken, so a line is never added twice over. An issued invoice is never touched: a credit note corrects it.
     *
     * @param list<Uuid>                 $noteIds
     * @param array<string, string>|null $quantities by delivery note line id
     *
     * @throws InvoiceNotFound               when the invoice is not the company's
     * @throws InvoiceNotDraft               when it is not a draft any more
     * @throws InvalidDeliveryNote           as `draftInvoice`, and on `invoiceId` when the notes are not of the draft's customer and
     *                                       establishment, or the draft is a credit note or a deposit invoice
     * @throws DeliveryNoteTransitionRefused as `draftInvoice`
     * @throws InvalidInvoice                when what a note says no longer makes an invoice line
     */
    public function addToDraft(Company $company, Uuid $invoiceId, array $noteIds, ?Uuid $actorUserId, ?array $quantities = null): void
    {
        if ([] === $noteIds) {
            throw new InvalidDeliveryNote('deliveryNoteIds', 'Delivery notes are added to an invoice at least one at a time.', 'value_required');
        }
        $named = \array_map(static fn (Uuid $id): string => $id->toRfc4122(), $noteIds);
        if (\count(array_unique($named)) !== \count($named)) {
            throw new InvalidDeliveryNote('deliveryNoteIds', 'Each delivery note is named once.', 'named_twice');
        }

        $this->transactions->run(function () use ($company, $invoiceId, $noteIds, $named, $actorUserId, $quantities): void {
            $invoice = $this->invoicing->ofId($company, $invoiceId, true) ?? throw new InvoiceNotFound();
            if (!$invoice->takesLines) {
                throw new InvalidDeliveryNote('invoiceId', self::NOT_AN_INVOICE, 'not_an_invoice');
            }
            [$notes, $lines] = $this->plan($company, $noteIds, $named, $quantities);
            if (!$notes[0]->getCustomer()->standingFor()->getId()->equals($invoice->customerId) || !$notes[0]->getEstablishment()->getId()->equals($invoice->establishmentId)) {
                throw new InvalidDeliveryNote('invoiceId', 'Delivery notes are added to an invoice of their customer and their establishment.', 'notes_other_party');
            }

            $this->invoicing->appendLines($company, $invoiceId, $lines, ['deliveryNoteIds' => \array_map(static fn (DeliveryNote $note): string => $note->getId()->toRfc4122(), $notes)], $actorUserId, $notes[0]->getTaxBasis());
        });
    }

    /**
     * What drafting one invoice from the selected notes would do with each, before it runs, as every bulk action is
     * previewed: each id once, in the order chosen, taken or skipped with its reason.
     * The invoice is the draft named, or else a new one for the customer and establishment of the first note that can go
     * on it, or, where the company invoices each party (`$eachParty`) and no draft is named, one new invoice for each.
     * Nothing is changed, and nothing is held: `draftInvoice`, `draftInvoices` and `addToDraft` check again as they run.
     *
     * @param list<Uuid> $noteIds
     *
     * @return list<InvoicingCheckRow>
     *
     * @throws InvalidDeliveryNote on `deliveryNoteIds` for no id or more than a selection holds, and on `invoiceId` for a
     *                             credit note or deposit invoice named
     * @throws InvoiceNotFound     when the invoice named is not the company's
     * @throws InvoiceNotDraft     when it is not a draft any more
     */
    public function check(Company $company, array $noteIds, ?Uuid $invoiceId = null, bool $eachParty = false): array
    {
        $unique = [];
        foreach ($noteIds as $id) {
            $unique[$id->toRfc4122()] ??= $id;
        }
        $most = $this->limits->most(ListLimits::SELECTION);
        if ([] === $unique || \count($unique) > $most) {
            throw new InvalidDeliveryNote('deliveryNoteIds', \sprintf('Invoicing in bulk takes 1 to %d delivery notes.', $most), 'selection_count', ['max' => $most]);
        }
        $target = null;
        if (null !== $invoiceId) {
            $target = $this->invoicing->ofId($company, $invoiceId, false) ?? throw new InvoiceNotFound();
            if (!$target->draft) {
                throw new InvoiceNotDraft('The invoice chosen is not a draft any more: delivery notes are added only to a draft.', 'target_not_draft');
            }
            if (!$target->takesLines) {
                throw new InvalidDeliveryNote('invoiceId', self::NOT_AN_INVOICE, 'not_an_invoice');
            }
        }
        $found = [];
        foreach ($this->notes->ofIdsInCompany(array_values($unique), $company->getId()) as $note) {
            $found[$note->getId()->toRfc4122()] = $note;
        }
        $left = $this->invoiced->taken($company->getId(), self::lineIds(array_values($found)));
        [$customer, $establishment, $basis] = null === $target ? [null, null, null] : [$target->customerId, $target->establishmentId, $target->taxBasis];
        $rows = [];
        foreach ($unique as $key => $id) {
            $note = $found[$key] ?? null;
            $skipped = match (true) {
                null === $note => InvoicingCheckRow::NOT_FOUND,
                DeliveryNoteStatus::Draft === $note->getStatus() => InvoicingCheckRow::DRAFT,
                DeliveryNoteStatus::Cancelled === $note->getStatus() => InvoicingCheckRow::CANCELLED,
                DeliveryNoteStatus::Invoiced === $note->getStatus() => InvoicingCheckRow::INVOICED,
                // A note handing over an issued invoice's goods was billed by that invoice already.
                $note->deliversInvoice() => InvoicingCheckRow::INVOICED,
                !self::anythingLeft($note, $left) => InvoicingCheckRow::NOTHING_LEFT,
                ($eachParty && null === $target) => null,
                null !== $customer && !$note->getCustomer()->standingFor()->getId()->equals($customer) => InvoicingCheckRow::OTHER_CUSTOMER,
                null !== $establishment && !$note->getEstablishment()->getId()->equals($establishment) => InvoicingCheckRow::OTHER_ESTABLISHMENT,
                null !== $basis && $note->getTaxBasis() !== $basis => InvoicingCheckRow::OTHER_TAX_BASIS,
                default => null,
            };
            if (null === $skipped && null === $customer) {
                [$customer, $establishment, $basis] = [$note->getCustomer()->standingFor()->getId(), $note->getEstablishment()->getId(), $note->getTaxBasis()];
            }
            $rows[] = new InvoicingCheckRow($id, $note, $skipped);
        }

        return $rows;
    }

    /** @param array<string, string> $taken by delivery note line id, what the invoices take */
    private static function anythingLeft(DeliveryNote $note, array $taken): bool
    {
        foreach ($note->getLines() as $line) {
            if (Decimal::of($line->getQuantity())->compare(Decimal::of($taken[$line->getId()->toRfc4122()] ?? '0')) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the notes asked for come to, checked: the notes in the order they were numbered, the invoice lines they make
     * and the header they share. Runs inside the caller's transaction, which holds the notes' rows.
     *
     * @param list<Uuid>                 $noteIds
     * @param list<string>               $named
     * @param array<string, string>|null $quantities
     *
     * @return array{list<DeliveryNote>, list<InvoiceLineOfNote>, InvoiceHeaderOfNotes}
     */
    private function plan(Company $company, array $noteIds, array $named, ?array $quantities): array
    {
        $notes = self::inNumberOrder($this->notes->lockedOfIdsInCompany($noteIds, $company->getId()));
        self::allFound($notes, $named);
        foreach ($notes as $note) {
            if (DeliveryNoteStatus::Validated !== $note->getStatus() && DeliveryNoteStatus::Delivered !== $note->getStatus()) {
                $refused = \sprintf('The delivery note %s is %s: only a validated or delivered note is invoiced.', self::reference($note), $note->getStatus()->value);
                $number = $note->getNumber();
                throw null === $number ? new DeliveryNoteTransitionRefused($refused, DeliveryNoteStatus::Cancelled === $note->getStatus() ? 'note_draft_cancelled' : 'note_draft_not_invoiceable') : new DeliveryNoteTransitionRefused($refused, 'note_not_invoiceable', ['reference' => $number]);
            }
            if ($note->deliversInvoice()) {
                throw new DeliveryNoteTransitionRefused(\sprintf('The delivery note %s hands over the goods of an issued invoice, which billed its goods: it is never invoiced again.', self::reference($note)), 'note_of_issued_invoice', ['reference' => self::reference($note)]);
            }
        }
        $first = $notes[0];
        foreach ($notes as $note) {
            if (!$note->getCustomer()->standingFor()->getId()->equals($first->getCustomer()->standingFor()->getId())) {
                throw new InvalidDeliveryNote('deliveryNoteIds', 'An invoice is drafted from delivery notes of one customer.', 'notes_one_customer');
            }
            if (!$note->getEstablishment()->getId()->equals($first->getEstablishment()->getId())) {
                throw new InvalidDeliveryNote('deliveryNoteIds', 'An invoice is drafted from delivery notes of one establishment, whose series numbers it.', 'notes_one_establishment');
            }
            if ($note->getTaxBasis() !== $first->getTaxBasis()) {
                throw new InvalidDeliveryNote('deliveryNoteIds', 'An invoice is drafted from delivery notes all priced net of tax, or all priced tax included.', 'notes_one_tax_basis');
            }
        }
        $taken = $this->invoiced->taken($company->getId(), self::lineIds($notes));
        $left = [];
        $units = [];
        foreach ($notes as $note) {
            foreach ($note->getLines() as $line) {
                $key = $line->getId()->toRfc4122();
                $left[$key] = Decimal::atLeastZero(Decimal::of($line->getQuantity())->sub(Decimal::of($taken[$key] ?? '0')));
                $units[$key] = $line->getUnit();
            }
        }
        if (null !== $quantities) {
            foreach ($quantities as $lineId => $quantity) {
                if (!isset($left[$lineId])) {
                    throw new InvalidDeliveryNote("quantities[$lineId]", \sprintf('The line %s is not on the notes asked for.', $lineId), 'unknown_choice');
                }
                $quantities[$lineId] = AskedQuantity::of($lineId, $quantity, $units[$lineId], $left[$lineId], 'left_to_invoice');
            }
        } elseif ([] === array_filter($left, static fn (\BcMath\Number $each): bool => $each->compare(0) > 0)) {
            $held = $this->invoiced->carrying($company->getId(), self::lineIds($notes))[0] ?? null;
            // A draft has no number yet, so the screen names it by what it is rather than by an identifier.
            $said = match (true) {
                null === $held => ['nothing_left_to_invoice', []],
                null === $held->number => ['notes_on_draft_invoice', []],
                default => ['notes_on_invoice', ['invoice' => $held->number]],
            };
            throw new DeliveryNoteTransitionRefused(\sprintf('Nothing is left to invoice on these delivery notes%s.', null === $held ? '' : \sprintf(': they are on the invoice %s, which is not cancelled', $held->number ?? $held->id->toRfc4122())), ...$said);
        }

        $parts = [];
        foreach ($notes as $note) {
            foreach ($note->getLines() as $line) {
                $key = $line->getId()->toRfc4122();
                $quantity = null === $quantities ? Decimal::format($left[$key], 3) : ($quantities[$key] ?? null);
                if (null === $quantity || (null === $quantities && $left[$key]->compare(0) <= 0)) {
                    continue;
                }
                $parts[] = [$line, $quantity];
            }
        }
        // A note delivering an accepted quote bills the discount the customer accepted on it, shared among the deliveries.
        $discounts = $this->quoteDiscounts->of($company, $parts);
        $lines = [];
        foreach ($parts as [$line, $quantity]) {
            // The note keeps the product it delivered; the invoice drafted from it names the one that product stands for now.
            $product = $line->getProduct()?->standingFor();
            [$discountRate, $discountAmount] = $discounts[$line->getId()->toRfc4122()] ?? [null, null];
            $lines[] = new InvoiceLineOfNote(
                $product,
                $line->getDescription(),
                $quantity,
                $line->getUnit(),
                $line->getUnitPriceNet(),
                \array_map(static fn (DeliveryNoteLineTax $tax): TaxComponent => $tax->getTaxComponent(), $line->getTaxes()),
                $line->getId(),
                LotCode::carried($product, $line->getLotCode()),
                $discountRate,
                $discountAmount,
            );
        }
        $references = array_values(array_unique(\array_map(static fn (DeliveryNote $note): string => $note->getHeader()->customerReference ?? '', $notes)));
        $header = new InvoiceHeaderOfNotes(self::lastDelivery($notes), 1 === \count($references) ? $references[0] : null, $first->getTaxBasis());

        return [$notes, $lines, $header];
    }

    /**
     * What of a note is still to invoice, line by line: what the company's invoices already take, drafts included, and the rest;
     * one cancelled takes nothing, one credited whole only what came back into stock.
     *
     * @return list<array{lineId: string, quantity: string, invoiced: string, left: string}>
     *
     * @throws DeliveryNoteNotFound
     */
    public function left(Company $company, Uuid $noteId): array
    {
        $note = $this->notes->ofIdInCompany($noteId, $company->getId()) ?? throw new DeliveryNoteNotFound();
        $taken = $this->invoiced->taken($company->getId(), self::lineIds([$note]));
        $lines = [];
        foreach ($note->getLines() as $line) {
            $key = $line->getId()->toRfc4122();
            $invoiced = Decimal::of($taken[$key] ?? '0');
            $lines[] = [
                'lineId' => $key,
                'quantity' => Decimal::format(Decimal::of($line->getQuantity()), 3),
                'invoiced' => Decimal::format($invoiced, 3),
                'left' => Decimal::format(Decimal::atLeastZero(Decimal::of($line->getQuantity())->sub($invoiced)), 3),
            ];
        }

        return $lines;
    }

    /**
     * Marks the company's notes carrying these lines invoiced by an issued invoice, each audited; a note the invoice
     * already marked is left alone.
     *
     * @param list<Uuid> $lineIds the delivery note lines the invoice's lines came from
     *
     * @return list<string> why a note was left as it was, one sentence each; none when every note was marked
     */
    public function markInvoiced(Uuid $companyId, Uuid $invoiceId, string $number, array $lineIds): array
    {
        if ([] === $lineIds) {
            return [];
        }

        return $this->transactions->run(function () use ($companyId, $invoiceId, $number, $lineIds): array {
            $left = [];
            foreach (self::inNumberOrder($this->notes->lockedOfLineIdsInCompany($lineIds, $companyId)) as $note) {
                if ($invoiceId->equals($note->getInvoicedByInvoiceId())) {
                    continue;
                }
                // A note is invoiced once the invoices issued take all of it; until then the rest is still to invoice. One
                // that cannot be invoiced at all is not skipped here: marking it says why.
                if ((DeliveryNoteStatus::Validated === $note->getStatus() || DeliveryNoteStatus::Delivered === $note->getStatus()) && $this->leavesSome($companyId, $note)) {
                    continue;
                }
                try {
                    $note->markInvoiced($invoiceId, $this->clock->now());
                } catch (DeliveryNoteTransitionRefused $refused) {
                    $left[] = $refused->getMessage();
                    continue;
                }
                $this->notes->save($note);
                $this->audit->record(new AuditEntry(ManageDeliveryNotes::ENTITY_TYPE, $note->getId(), self::INVOICED, null, ['invoiceId' => $invoiceId->toRfc4122(), 'number' => $number], $companyId));
            }

            return $left;
        });
    }

    /**
     * Once a credit note is issued, puts the invoiced notes carrying these lines back to what they were before their
     * invoice, each audited, when the invoices issued no longer take all of them: the invoice was credited whole, and what
     * did not come back into stock is still to invoice. A credit note of a part of an invoice leaves its notes invoiced.
     *
     * @param string     $number  the credit note's
     * @param list<Uuid> $lineIds the delivery note lines the credited invoice's lines came from
     */
    public function invoiceCredited(Uuid $companyId, Uuid $creditNoteId, string $number, array $lineIds): void
    {
        if ([] === $lineIds) {
            return;
        }

        $this->transactions->run(function () use ($companyId, $creditNoteId, $number, $lineIds): void {
            foreach (self::inNumberOrder($this->notes->lockedOfLineIdsInCompany($lineIds, $companyId)) as $note) {
                if (DeliveryNoteStatus::Invoiced !== $note->getStatus() || !$this->leavesSome($companyId, $note)) {
                    continue;
                }
                $note->leftToInvoiceAgain($this->clock->now());
                $this->notes->save($note);
                $this->audit->record(new AuditEntry(ManageDeliveryNotes::ENTITY_TYPE, $note->getId(), self::INVOICE_CREDITED, null, ['invoiceId' => $creditNoteId->toRfc4122(), 'number' => $number], $companyId));
            }
        });
    }

    /** Whether the invoices issued leave some of the note to invoice. */
    private function leavesSome(Uuid $companyId, DeliveryNote $note): bool
    {
        return self::anythingLeft($note, $this->invoiced->taken($companyId, self::lineIds([$note]), true));
    }

    /**
     * @param list<DeliveryNote> $notes
     * @param list<string>       $named
     *
     * @throws InvalidDeliveryNote on `deliveryNoteIds` for an id no note of the company has
     */
    private static function allFound(array $notes, array $named): void
    {
        $found = \array_map(static fn (DeliveryNote $note): string => $note->getId()->toRfc4122(), $notes);
        foreach ($named as $id) {
            if (!\in_array($id, $found, true)) {
                throw new InvalidDeliveryNote('deliveryNoteIds', \sprintf('No delivery note of this company has the id %s.', $id), 'unknown_choice');
            }
        }
    }

    /**
     * @param list<DeliveryNote> $notes
     *
     * @return list<DeliveryNote> by issue day, then number
     */
    private static function inNumberOrder(array $notes): array
    {
        usort($notes, static fn (DeliveryNote $a, DeliveryNote $b): int => [$a->getIssueDate(), \strlen($a->getNumber() ?? ''), $a->getNumber()] <=> [$b->getIssueDate(), \strlen($b->getNumber() ?? ''), $b->getNumber()]);

        return $notes;
    }

    /**
     * @param list<DeliveryNote> $notes
     *
     * @return list<Uuid>
     */
    private static function lineIds(array $notes): array
    {
        $ids = [];
        foreach ($notes as $note) {
            foreach ($note->getLines() as $line) {
                $ids[] = $line->getId();
            }
        }

        return $ids;
    }

    /** @param list<DeliveryNote> $notes */
    private static function lastDelivery(array $notes): ?\DateTimeImmutable
    {
        $last = null;
        foreach ($notes as $note) {
            $day = $note->getHeader()->deliveryDate;
            if (null !== $day && (null === $last || $day > $last)) {
                $last = $day;
            }
        }

        return $last;
    }

    private static function reference(DeliveryNote $note): string
    {
        return $note->getNumber() ?? $note->getId()->toRfc4122();
    }

    public function auditActions(): array
    {
        return [
            self::INVOICED => new Recorded(ManageDeliveryNotes::ENTITY_TYPE, AuditScope::Company),
            self::INVOICE_CREDITED => new Recorded(ManageDeliveryNotes::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
