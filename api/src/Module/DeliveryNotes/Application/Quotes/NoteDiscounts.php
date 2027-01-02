<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Application\Quotes;

use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Module\DeliveryNotes\Application\Invoices\DeliverableInvoices;
use App\Module\DeliveryNotes\Application\Invoices\InvoiceLineToDeliver;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNote;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNoteLine;
use App\Module\DeliveryNotes\Domain\Repository\DeliveryNoteRepository;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteStatus;
use App\Tenancy\Domain\Model\Company;
use BcMath\Number;
use Symfony\Component\Uid\Uuid;

/**
 * The discount each line of a note delivering an accepted quote, or handing over an issued invoice's goods, carries, so
 * the note reads what the customer accepted or was billed. A note validated or cancelled keeps its own on its lines, and says that whatever stands beside it. A draft's is worked out
 * as it is read: a rate is the quote line's rate; an amount is shared by quantity (`DiscountShare`) among the drafts in
 * the order they were made, then their lines, once the notes that keep a share have theirs, the line that completes the
 * quote line giving what is left of it. The invoices share the amount in the order they bill it (`QuoteDiscounts`), which
 * is the same when notes are invoiced in turn. Reads, never locks: as many queries whatever the number of notes.
 */
final readonly class NoteDiscounts
{
    public function __construct(
        private DeliverableQuotes $quotes,
        private DeliverableInvoices $invoices,
        private DeliveryNoteRepository $notes,
        private CurrencyScales $scales,
    ) {
    }

    /**
     * @param list<DeliveryNote> $notes     the company's, saved or not
     * @param Uuid|null          $replacing a draft the one note given stands for, unsaved: its saved lines are left out, and
     *                                      the note given takes its place in the order
     *
     * @return array<string, array{?string, ?string}> the discount rate or amount by note line id; a line that delivers no
     *                                                other document's line, or one with no discount, is absent
     */
    public function of(Company $company, array $notes, ?Uuid $replacing = null): array
    {
        $discounts = [];
        $sources = [];
        $quoted = [];
        $invoiced = [];
        foreach ($notes as $note) {
            foreach ($note->getLines() as $line) {
                $source = self::source($line);
                if ($line->keepsDiscount()) {
                    $discounts[$line->getId()->toRfc4122()] = [$line->getDiscountRate(), $line->getDiscountAmount()];
                } elseif (null !== $source) {
                    $sources[$source->toRfc4122()] = $source;
                    if (null !== $line->getSourceQuoteLineId()) {
                        $quoted[$source->toRfc4122()] = $source;
                    } else {
                        $invoiced[$source->toRfc4122()] = $source;
                    }
                }
            }
        }
        if ([] === $sources) {
            return $discounts;
        }
        $sourceLines = [];
        foreach ([...([] === $quoted ? [] : $this->quotes->ofLines($company, array_values($quoted), false)), ...([] === $invoiced ? [] : $this->invoices->ofLines($company, array_values($invoiced), false))] as $document) {
            foreach ($document->lines as $sourceLine) {
                $sourceLines[$sourceLine->id->toRfc4122()] = $sourceLine;
            }
        }
        $scale = $this->scales->of($company->getCurrency());
        $shares = $this->shares($company, $notes, $sourceLines, $sources, $replacing, $scale);
        foreach ($notes as $note) {
            foreach ($note->getLines() as $line) {
                $id = $line->getId()->toRfc4122();
                $sourceLine = $sourceLines[self::source($line)?->toRfc4122() ?? ''] ?? null;
                if (isset($discounts[$id]) || null === $sourceLine) {
                    continue;
                }
                if (null !== $sourceLine->discountRate) {
                    $discounts[$id] = [$sourceLine->discountRate, null];
                } elseif (null !== $sourceLine->discountAmount && 0 !== Decimal::of($sourceLine->discountAmount)->compare(0)) {
                    // A cancelled note that kept nothing is no part of the sharing: it says what it would have given alone.
                    $share = $shares[$id] ?? DiscountShare::of(Decimal::of($sourceLine->discountAmount), Decimal::of($sourceLine->quantity), Decimal::zero(), Decimal::zero(), $line->getQuantity(), $line->getUnitPriceNet(), $scale);
                    $discounts[$id] = [null, Decimal::format($share, 3)];
                }
            }
        }

        return $discounts;
    }

    /**
     * What each line not cancelled that keeps no share gives of its source line's amount, by line id: the kept shares are
     * given first, then the lines take theirs in their order.
     *
     * @param list<DeliveryNote>                                     $notes
     * @param array<string, QuoteLineToDeliver|InvoiceLineToDeliver> $sourceLines
     * @param array<string, Uuid>                                    $sources     the lines to share, by id
     *
     * @return array<string, Number>
     */
    private function shares(Company $company, array $notes, array $sourceLines, array $sources, ?Uuid $replacing, int $scale): array
    {
        $shared = array_filter($sources, static function (string $key) use ($sourceLines): bool {
            $sourceLine = $sourceLines[$key] ?? null;

            return null !== $sourceLine && null === $sourceLine->discountRate && null !== $sourceLine->discountAmount && 0 !== Decimal::of($sourceLine->discountAmount)->compare(0);
        }, \ARRAY_FILTER_USE_KEY);
        $shares = [];
        foreach ($this->sequence($company, $notes, $shared, $replacing) as $key => $lines) {
            $sourceLine = $sourceLines[$key];
            $before = Decimal::zero();
            $given = Decimal::zero();
            foreach ($lines as [, $quantity, , $kept]) {
                if (null !== $kept) {
                    $before = $before->add(Decimal::of($quantity));
                    $given = $given->add(Decimal::of($kept));
                }
            }
            foreach ($lines as $id => [, $quantity, $unitPrice, $kept]) {
                if (null === $kept) {
                    $shares[$id] = DiscountShare::of(Decimal::of((string) $sourceLine->discountAmount), Decimal::of($sourceLine->quantity), $before, $given, $quantity, $unitPrice, $scale);
                    $before = $before->add(Decimal::of($quantity));
                    $given = $given->add($shares[$id]);
                }
            }
        }

        return $shares;
    }

    /**
     * The lines not cancelled delivering each source line, saved and these notes' own as they stand, in the order their
     * notes were made, then their lines: a revision writes a draft's lines anew, which must not move it among the notes.
     *
     * @param list<DeliveryNote>  $notes
     * @param array<string, Uuid> $sourceLineIds
     *
     * @return array<string, array<string, array{string, string, string, string|null}>> place, quantity, price and share
     *                                                                                  kept, by line id, by source line id
     */
    private function sequence(Company $company, array $notes, array $sourceLineIds, ?Uuid $replacing): array
    {
        if ([] === $sourceLineIds) {
            return [];
        }
        $given = [];
        foreach ($notes as $note) {
            foreach ($note->getLines() as $line) {
                $given[$line->getId()->toRfc4122()] = true;
            }
        }
        $sequence = [];
        foreach ($this->notes->quantitiesDelivering($company->getId(), array_values($sourceLineIds)) as $sourceLineId => $lines) {
            foreach ($lines as $line) {
                $id = $line['id']->toRfc4122();
                if (!isset($given[$id]) && !(null !== $replacing && $line['noteId']->equals($replacing))) {
                    $sequence[$sourceLineId][$id] = [self::place($line['noteId'], $line['id']), $line['quantity'], $line['unitPriceNet'], $line['discountAmount']];
                }
            }
        }
        foreach ($notes as $note) {
            if (DeliveryNoteStatus::Cancelled === $note->getStatus()) {
                continue;
            }
            foreach ($note->getLines() as $line) {
                $key = self::source($line)?->toRfc4122();
                if (null !== $key && isset($sourceLineIds[$key])) {
                    $sequence[$key][$line->getId()->toRfc4122()] = [self::place($replacing ?? $note->getId(), $line->getId()), $line->getQuantity(), $line->getUnitPriceNet(), $line->getDiscountAmount()];
                }
            }
        }

        return \array_map(static function (array $lines): array {
            uasort($lines, static fn (array $one, array $other): int => strcmp($one[0], $other[0]));

            return $lines;
        }, $sequence);
    }

    /** The line of the other document this one delivers: its quote's, or its invoice's; null for a line of the note's own. */
    private static function source(DeliveryNoteLine $line): ?Uuid
    {
        return $line->getSourceQuoteLineId() ?? $line->getSourceInvoiceLineId();
    }

    /** Where a line stands among those delivering its source line: its note's, then its own, both made in time order. */
    private static function place(Uuid $noteId, Uuid $lineId): string
    {
        return $noteId->toRfc4122().'/'.$lineId->toRfc4122();
    }
}
