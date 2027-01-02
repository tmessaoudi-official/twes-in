<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Application;

use App\Audit\Application\AuditEntry;
use App\Audit\Application\AuditTrail;
use App\Audit\Application\DeclaresAuditActions;
use App\Audit\Domain\ValueObject\AuditScope;
use App\Audit\Domain\ValueObject\Recorded;
use App\Fiscal\Application\DocumentNames;
use App\Fiscal\Application\Regime\ExcludedTaxFamilies;
use App\Fiscal\Domain\Model\Unit;
use App\Module\Customers\Application\PartyAtIssueSettings;
use App\Module\DeliveryNotes\Application\Invoices\InvoiceLines;
use App\Module\DeliveryNotes\Application\Invoicing\InvoicedLines;
use App\Module\DeliveryNotes\Application\Quotes\NoteDiscounts;
use App\Module\DeliveryNotes\Application\Quotes\QuoteLines;
use App\Module\DeliveryNotes\Domain\Exception\DeliveryNoteNotDraft;
use App\Module\DeliveryNotes\Domain\Exception\DeliveryNoteTransitionRefused;
use App\Module\DeliveryNotes\Domain\Exception\InvalidDeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNoteLine;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNoteLineTax;
use App\Module\DeliveryNotes\Domain\Repository\DeliveryNoteRepository;
use App\Settings\Application\ReadSetting;
use App\Settings\Application\SettingContext;
use App\Shared\Application\DomainEvents;
use App\Shared\Application\Receivers\ChooseReceiver;
use App\Shared\Application\Receivers\ReceiverChoice;
use App\Shared\Application\ShortSales\LinesRefused;
use App\Shared\Application\ShortSales\SaleStock;
use App\Shared\Application\ShortSales\ShortOfStock;
use App\Shared\Application\ShortSales\ShortSaleConsent;
use App\Shared\Application\ShortSales\SoldDocument;
use App\Shared\Application\ShortSales\SoldLine;
use App\Shared\Application\Transactions;
use App\Shared\Domain\ValueObject\Receiver;
use App\Shared\Domain\ValueObject\ReceiverRule;
use App\Shared\Domain\ValueObject\Refusal;
use App\Tenancy\Application\Company\CompanyLogo;
use App\Tenancy\Application\Numbering\AllocateNumber;
use App\Tenancy\Application\Numbering\NoNumberingSeries;
use App\Tenancy\Domain\Exception\InvalidNumbering;
use App\Tenancy\Domain\Model\Company;
use App\Texts\Application\PrintedWordings;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A delivery note past its draft: validated (numbered, in the transaction that stores it), delivered, or cancelled
 * unless an invoice takes some of it. What a note records happening is published once it is stored,
 * and every move is audited.
 */
final readonly class DeliveryNoteWorkflow implements DeclaresAuditActions
{
    public const string DOCUMENT_TYPE = 'delivery_note';
    public const string VALIDATED = 'delivery_note.validated';
    public const string DELIVERED = 'delivery_note.delivered';
    public const string CANCELLED = 'delivery_note.cancelled';
    public const string RECEIVER_CORRECTED = 'delivery_note.receiver_corrected';

    public function __construct(
        private DeliveryNoteRepository $notes,
        private InvoicedLines $invoiced,
        private AllocateNumber $numbers,
        private Transactions $transactions,
        private DeliveryNoteTotals $totals,
        private DomainEvents $events,
        private AuditTrail $audit,
        private ClockInterface $clock,
        private ReadSetting $settings,
        private DocumentNames $names,
        private ExcludedTaxFamilies $excluded,
        private QuoteLines $quoteLines,
        private InvoiceLines $invoiceLines,
        private ChooseReceiver $receivers,
        private SaleStock $stock,
        private CompanyLogo $logos,
        private PrintedWordings $wordings,
        private NoteDiscounts $discounts,
    ) {
    }

    /**
     * @throws DeliveryNoteNotFound
     * @throws DeliveryNoteNotDraft
     * @throws InvalidDeliveryNote
     * @throws NoNumberingSeries       when the note's establishment numbers no delivery note
     * @throws InvalidNumbering        when the company's day comes before the month of the series' last number
     * @throws DeliveryNoteNumberTaken when another establishment of the company already gave the number
     * @throws ShortOfStock            when « Sortie sans stock enregistré » refuses what it takes, or asks it confirmed
     * @throws LinesRefused            when the company refuses a named lot that cannot hand over what its line says
     */
    public function validate(Company $company, Uuid $id, ?Uuid $actorUserId, ?ShortSaleConsent $consent = null): DeliveryNote
    {
        // Held until this transaction ends and read as it stands, before the series: a request that read the draft
        // before another validated it is refused here, and takes no number.
        $note = $this->transactions->run(fn (): DeliveryNote => $this->told($this->numbered($company, $this->locked($company, $id), $actorUserId, null, $consent)));

        return $note;
    }

    /**
     * Numbers a draft and marks it delivered now, in one transaction recording both moves: the two steps a shop that
     * hands the goods over as it writes the note would otherwise take one after the other. Either both happen or none.
     *
     * @throws DeliveryNoteNotFound
     * @throws DeliveryNoteNotDraft
     * @throws InvalidDeliveryNote
     * @throws NoNumberingSeries
     * @throws InvalidNumbering
     * @throws DeliveryNoteNumberTaken
     * @throws DeliveryNoteTransitionRefused
     * @throws ShortOfStock
     * @throws LinesRefused
     */
    public function validateAndDeliver(Company $company, Uuid $id, ?Uuid $actorUserId, ?ReceiverChoice $receivedBy = null, ?ShortSaleConsent $consent = null): DeliveryNote
    {
        $note = $this->transactions->run(function () use ($company, $id, $actorUserId, $receivedBy, $consent): DeliveryNote {
            $note = $this->locked($company, $id);
            // Named as it is validated, so the note's issued print says who received.
            $receiver = null === $receivedBy ? null : $this->receiver($company, $note, $receivedBy, $actorUserId);
            $note = $this->numbered($company, $note, $actorUserId, $receiver, $consent);

            return $this->told($this->delivered($company, $note, null, null, $actorUserId, asIssued: true));
        });

        return $note;
    }

    /**
     * @param \DateTimeImmutable|null $deliveredAt the moment the goods arrived; left out, now
     * @param ReceiverChoice|null     $receivedBy  who received them; left out, whoever the draft named
     *
     * @throws DeliveryNoteNotFound
     * @throws DeliveryNoteTransitionRefused
     * @throws InvalidDeliveryNote
     */
    public function deliver(Company $company, Uuid $id, ?\DateTimeImmutable $deliveredAt, ?Uuid $actorUserId, ?ReceiverChoice $receivedBy = null): DeliveryNote
    {
        $note = $this->transactions->run(fn (): DeliveryNote => $this->told($this->delivered($company, $this->locked($company, $id), $deliveredAt, $receivedBy, $actorUserId)));

        return $note;
    }

    /**
     * Who received a numbered note's goods, put right, or nobody when someone was named by mistake. Recorded by the field
     * it changed, never the name: the journal keeps no one's name.
     *
     * @throws DeliveryNoteNotFound
     * @throws DeliveryNoteTransitionRefused
     * @throws InvalidDeliveryNote
     */
    public function correctReceiver(Company $company, Uuid $id, ?ReceiverChoice $receivedBy, ?Uuid $actorUserId): DeliveryNote
    {
        return $this->transactions->run(function () use ($company, $id, $receivedBy, $actorUserId): DeliveryNote {
            $note = $this->locked($company, $id);
            $receiver = $this->receiver($company, $note, $receivedBy, $actorUserId);
            $refused = DeliveryNoteSettings::receiverRule($this->settings, $note)->refusal($receiver);
            if (null !== $refused) {
                throw new InvalidDeliveryNote('receivedBy', $refused->message, $refused->reason, $refused->params);
            }
            if ($note->correctReceiver($receiver, $this->clock->now(), $actorUserId)) {
                $this->notes->save($note);
                $this->record($company, $note, self::RECEIVER_CORRECTED, ['fields' => ['receivedBy']], $actorUserId);
            }

            return $note;
        });
    }

    /**
     * @throws DeliveryNoteNotFound
     * @throws DeliveryNoteTransitionRefused
     */
    public function cancel(Company $company, Uuid $id, ?Uuid $actorUserId): DeliveryNote
    {
        // The note is held while the invoices carrying it are read: a conversion that locks it waits, or is waited for.
        $note = $this->transactions->run(function () use ($company, $id, $actorUserId): DeliveryNote {
            $note = $this->locked($company, $id);
            $lines = \array_map(static fn (DeliveryNoteLine $line): Uuid => $line->getId(), $note->getLines());
            $invoice = [] === $lines ? null : ($this->invoiced->carrying($company->getId(), $lines)[0] ?? null);
            if (null !== $invoice) {
                $reference = $note->getNumber() ?? $note->getId()->toRfc4122();
                if ($invoice->creditedWhole && null !== $invoice->number) {
                    // Cancelled, the note would bring back a second time what the credit note did.
                    throw new DeliveryNoteTransitionRefused(\sprintf('Goods of the delivery note %s came back into stock with a credit note of the invoice %s: it is not cancelled any more.', $reference, $invoice->number), 'note_goods_returned', ['reference' => $reference, 'invoice' => $invoice->number]);
                }
                // An issued invoice is named by its number; a draft has none yet, and is what can be cancelled first.
                throw null === $invoice->number ? new DeliveryNoteTransitionRefused(\sprintf('The delivery note %s is on a draft invoice: cancel that draft first.', $reference), 'note_on_draft_invoice', ['reference' => $reference]) : new DeliveryNoteTransitionRefused(\sprintf('The delivery note %s is on the invoice %s, which is not cancelled.', $reference, $invoice->number), 'note_on_invoice', ['reference' => $reference, 'invoice' => $invoice->number]);
            }
            // Read as it stands: once cancelled, a draft takes no share of its quote's discount any more.
            $discounts = $this->discounts->of($company, [$note]);
            $note->cancel($this->clock->now(), $actorUserId, $this->totals->pointOf($note));
            $note->keepDiscounts($discounts);
            $this->notes->save($note);
            $this->record($company, $note, self::CANCELLED, [], $actorUserId);

            return $this->told($note);
        });

        return $note;
    }

    /** The note's events go out inside its change's transaction, stored with it (the outbox). */
    private function told(DeliveryNote $note): DeliveryNote
    {
        $this->events->publish(...$note->releaseEvents());

        return $note;
    }

    private function numbered(Company $company, DeliveryNote $note, ?Uuid $actorUserId, ?Receiver $receiver = null, ?ShortSaleConsent $consent = null): DeliveryNote
    {
        $note->assertDraft('is validated', validating: true);
        // A draft put back from « Récemment supprimés » was never moved by a merge made meanwhile.
        // Or deactivated since, where the company refuses it a new document.
        if ($note->getCustomer()->isMergedAway() || (!$note->getCustomer()->isActive() && PartyAtIssueSettings::REFUSED === $this->settings->text(new SettingContext($company), PartyAtIssueSettings::INACTIVE_PARTY))) {
            throw new InvalidDeliveryNote('customerId', $note->getCustomer()->whySwitchedOff(), ...$note->getCustomer()->switchedOffReason());
        }
        $this->chargedByItsRegimes($company, $note);
        $this->stillDeliverable($company, $note);
        $consent ??= new ShortSaleConsent();
        $sold = $this->stockedEnough($company, $note, $consent);
        $allocated = $this->numbers->allocate($company, $note->getEstablishment(), self::DOCUMENT_TYPE);
        if ($this->notes->numberTaken($company->getId(), $allocated->number)) {
            throw new DeliveryNoteNumberTaken(\sprintf('The number %s is already on another delivery note of this company: give the delivery note series of establishment %s a format with {EST}, so that establishments number apart.', $allocated->number, $note->getEstablishment()->getCode()), $allocated->number, $note->getEstablishment()->getCode(), self::DOCUMENT_TYPE);
        }
        $printing = DeliveryNotePrinting::today($this->settings, $note);
        $units = \array_map(static fn (DeliveryNoteLine $line): Unit => $line->getUnit(), $note->getLines());
        $note->validate($allocated->number, $allocated->issueDate, $printing, $this->names->now($company, $printing->language, $units), $this->clock->now(), $receiver, DeliveryNoteSettings::receiverRule($this->settings, $note), $actorUserId, $this->totals->pointOf($note), logo: $this->logos->currentFile($company), wording: $this->wordings->inForce($company->getId(), $printing->language));
        // Shared under the quote's lock, which `stillDeliverable` took: two notes validated at once share one after the other.
        $discounts = $this->discounts->of($company, [$note]);
        $note->keepDiscounts($discounts);
        $this->totals->checked($note, $discounts);
        $this->notes->save($note);
        // The read above answers at once and takes no lock; what decides is read again under the stock's locks here, so
        // two notes taking the last unit at the same moment cannot both pass. A refusal rolls the number back.
        $this->stock->takeOut($company, $note->getEstablishment()->getId(), $consent, new SoldDocument(false, $note->getId(), $allocated->number), $sold);
        $this->record($company, $note, self::VALIDATED, ['number' => $allocated->number], $actorUserId);

        return $note;
    }

    private function delivered(Company $company, DeliveryNote $note, ?\DateTimeImmutable $deliveredAt, ?ReceiverChoice $receivedBy, ?Uuid $actorUserId, bool $asIssued = false): DeliveryNote
    {
        $now = $this->clock->now();
        $rule = DeliveryNoteSettings::receiverRule($this->settings, $note);
        // A choice naming nobody (the field emptied) records nobody; no choice at all keeps whoever the draft named, unless
        // « Reçu par » was switched off since: the dialog then shows no field and says the name is not kept.
        $receiver = null === $receivedBy
            ? (ReceiverRule::Off === $rule ? null : $note->getHeader()->receivedBy)
            : $this->receiver($company, $note, $receivedBy, $actorUserId);
        $note->deliver($deliveredAt ?? $now, $now, $rule, $receiver, $asIssued);
        $this->notes->save($note);
        $this->record($company, $note, self::DELIVERED, ['deliveryDate' => $note->getHeader()->deliveryDate?->format('Y-m-d')], $actorUserId);

        return $note;
    }

    /**
     * « Sortie sans stock enregistré », read before the series: a sale its rule refuses, or one it asks confirmed that
     * nobody who may confirmed, takes no number and moves nothing. A draft is never asked: its line stays red until then.
     *
     * @return list<SoldLine> what the note sells, which SaleStock::takeOut takes out under the stock's locks once it is numbered
     *
     * @throws InvalidDeliveryNote when the company refuses a line counted in another unit than its stock
     * @throws ShortOfStock
     */
    private function stockedEnough(Company $company, DeliveryNote $note, ShortSaleConsent $consent): array
    {
        $lines = [];
        foreach ($note->getLines() as $index => $line) {
            // A line handing over an issued invoice's goods takes nothing: the invoice took them.
            if (null === $line->getSourceInvoiceLineId()) {
                $lines[] = new SoldLine($index, $line->getProduct()?->getId(), $line->getQuantity(), $line->getUnit()->getId(), $line->getLotCode());
            }
        }
        // No unit converts into another, so a line counted in another unit than its stock moves nothing; a company that
        // wants its stock exact refuses it here rather than see it said after the sale.
        $otherUnit = [] === $lines ? null : $this->stock->inAnotherUnit($company, $lines);
        if (null !== $otherUnit) {
            throw new InvalidDeliveryNote(\sprintf('lines[%d].unitId', $otherUnit->index), \sprintf('The stock of %s is counted in %s: this line moves no stock, which the company refuses.', $otherUnit->productReference, $otherUnit->stockUnit), 'stock_unit_differs', $otherUnit->params());
        }
        $refused = [] === $lines ? null : $this->stock->shortfall($company, $note->getEstablishment()->getId(), $consent->roleId, $lines)->refusal($consent);
        if (null !== $refused) {
            throw $refused;
        }

        return $lines;
    }

    /**
     * What the draft delivers of a quote or an invoice is checked again, under their locks, as it was when saved: a draft
     * put back from « Récemment supprimés », or one a credit note or an invoice of the whole quote overtook, would
     * otherwise deliver what is no longer left, its goods leaving stock and billed twice.
     *
     * @throws InvalidDeliveryNote
     */
    private function stillDeliverable(Company $company, DeliveryNote $note): void
    {
        $lines = \array_map(static fn (DeliveryNoteLine $line): DeliveryNoteLineInput => new DeliveryNoteLineInput(
            $line->getProduct()?->getId(),
            $line->getDescription(),
            $line->getQuantity(),
            $line->getUnit()->getId(),
            $line->getUnitPriceNet(),
            \array_map(static fn (DeliveryNoteLineTax $tax): Uuid => $tax->getTaxComponent()->getId(), $line->getTaxes()),
            $line->getLotCode(),
            $line->getSourceQuoteLineId(),
            $line->getSourceInvoiceLineId(),
        ), $note->getLines());
        [, $fromInvoices] = $this->invoiceLines->resolved($company, $lines, $note->getCustomer(), $note->getEstablishment(), $note, true);
        foreach ($note->getLines() as $line) {
            $line->chargeAsInvoiced($fromInvoices['charged'][$line->getSourceInvoiceLineId()?->toRfc4122() ?? ''] ?? []);
        }
        $this->quoteLines->resolved($company, $lines, $note->getCustomer(), $note->getEstablishment(), $note, true);
    }

    /**
     * Who the person named, among the note's customer's contacts or typed; null when they named nobody; the receiver the
     * note already names when that is who they named.
     *
     * @throws InvalidDeliveryNote
     */
    private function receiver(Company $company, DeliveryNote $note, ?ReceiverChoice $receivedBy, ?Uuid $actorUserId): ?Receiver
    {
        $current = $note->getHeader()->receivedBy;
        if (null !== $receivedBy && $receivedBy->names($current)) {
            return $current;
        }
        $receiver = $this->receivers->receiver($company, $note->getCustomer()->getId(), $receivedBy, $actorUserId);
        if ($receiver instanceof Refusal) {
            throw new InvalidDeliveryNote('receivedBy', $receiver->message, $receiver->reason, $receiver->params);
        }

        return $receiver;
    }

    /** Held until the transaction ends and read as it stands: a status check on it cannot be overtaken by another request. */
    private function locked(Company $company, Uuid $id): DeliveryNote
    {
        return $this->notes->lockedOfIdsInCompany([$id], $company->getId())[0] ?? throw new DeliveryNoteNotFound();
    }

    /** @param array<string, mixed> $changes */
    private function record(Company $company, DeliveryNote $note, string $action, array $changes, ?Uuid $actorUserId): void
    {
        $this->audit->record(new AuditEntry(ManageDeliveryNotes::ENTITY_TYPE, $note->getId(), $action, $actorUserId, $changes, $company->getId()));
    }

    /**
     * Every tax the draft carries is still one its customer's regime and its company's charge: either may have changed
     * since the draft was saved, and the validation refuses rather than drop a tax, which would choose a fiscal answer for
     * the person validating. A line of an issued invoice charges nothing: it keeps the taxes that invoice charged, under
     * the regimes it was issued in.
     *
     * @throws InvalidDeliveryNote
     */
    private function chargedByItsRegimes(Company $company, DeliveryNote $note): void
    {
        $regime = $note->getCustomer()->getTaxRegime();
        foreach ($note->getLines() as $index => $line) {
            if (null !== $line->getSourceInvoiceLineId()) {
                continue;
            }
            foreach ($line->getTaxes() as $tax) {
                $leftOutBy = $this->excluded->regimeLeavingOut($company, $regime, $tax->getTaxComponent()->getFamily());
                if (null !== $leftOutBy) {
                    throw (new InvalidDeliveryNote('taxComponentIds', \sprintf('The %s regime does not charge %s.', $leftOutBy, $tax->getCode()), 'regime_excludes_tax', ['tax' => $tax->getCode()]))->within("lines[$index]");
                }
            }
        }
    }

    public function auditActions(): array
    {
        return [
            self::CANCELLED => new Recorded(ManageDeliveryNotes::ENTITY_TYPE, AuditScope::Company),
            self::DELIVERED => new Recorded(ManageDeliveryNotes::ENTITY_TYPE, AuditScope::Company),
            self::VALIDATED => new Recorded(ManageDeliveryNotes::ENTITY_TYPE, AuditScope::Company),
            self::RECEIVER_CORRECTED => new Recorded(ManageDeliveryNotes::ENTITY_TYPE, AuditScope::Company),
        ];
    }
}
