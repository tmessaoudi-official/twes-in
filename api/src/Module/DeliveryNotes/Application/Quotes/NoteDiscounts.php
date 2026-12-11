<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Application\Quotes;

use App\Fiscal\Application\CurrencyScales;
use App\Fiscal\Domain\Calculation\Decimal;
use App\Module\DeliveryNotes\Domain\Model\DeliveryNote;
use App\Module\DeliveryNotes\Domain\Repository\DeliveryNoteRepository;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteStatus;
use App\Tenancy\Domain\Model\Company;
use Symfony\Component\Uid\Uuid;

/**
 * The discount each line of a note delivering an accepted quote carries, so the note reads what the customer accepted:
 * a rate is the quote line's rate; an amount is shared by quantity in the order the notes were made, then their lines, a line giving
 * what is due once its quantity is delivered less what the lines before it gave, rounded to the currency, the line that
 * completes the quote line giving what is left of it. A note's share never changes when it or another note is invoiced;
 * the invoices share the amount in the order they bill it (`QuoteDiscounts`), which is the same when notes are invoiced
 * in turn. Reads, never locks: two queries whatever the number of notes.
 */
final readonly class NoteDiscounts
{
    public function __construct(
        private DeliverableQuotes $quotes,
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
     *                                                quote line, or one with no discount, is absent
     */
    public function of(Company $company, array $notes, ?Uuid $replacing = null): array
    {
        $sources = [];
        foreach ($notes as $note) {
            foreach ($note->getLines() as $line) {
                $source = $line->getSourceQuoteLineId();
                if (null !== $source) {
                    $sources[$source->toRfc4122()] = $source;
                }
            }
        }
        if ([] === $sources) {
            return [];
        }
        $quoteLines = [];
        foreach ($this->quotes->ofLines($company, array_values($sources), false) as $quote) {
            foreach ($quote->lines as $quoteLine) {
                $quoteLines[$quoteLine->id->toRfc4122()] = $quoteLine;
            }
        }
        $amounts = array_values(array_filter($sources, static function (Uuid $id) use ($quoteLines): bool {
            $quoteLine = $quoteLines[$id->toRfc4122()] ?? null;

            return null !== $quoteLine && null === $quoteLine->discountRate && null !== $quoteLine->discountAmount && 0 !== Decimal::of($quoteLine->discountAmount)->compare(0);
        }));
        $sequence = $this->sequence($company, $notes, $amounts, $replacing);
        $scale = $this->scales->of($company->getCurrency());

        $discounts = [];
        foreach ($notes as $note) {
            foreach ($note->getLines() as $line) {
                $key = $line->getSourceQuoteLineId()?->toRfc4122();
                $quoteLine = null === $key ? null : ($quoteLines[$key] ?? null);
                if (null === $key || null === $quoteLine) {
                    continue;
                }
                if (null !== $quoteLine->discountRate) {
                    $discounts[$line->getId()->toRfc4122()] = [$quoteLine->discountRate, null];
                    continue;
                }
                if (!isset($sequence[$key])) {
                    continue;
                }
                $whole = Decimal::of((string) $quoteLine->discountAmount);
                $ordered = Decimal::of($quoteLine->quantity);
                $place = self::place($replacing ?? $note->getId(), $line->getId());
                $before = Decimal::sum(array_values(array_map(
                    static fn (array $earlier): \BcMath\Number => Decimal::of($earlier[1]),
                    array_filter($sequence[$key], static fn (array $earlier): bool => strcmp($earlier[0], $place) < 0),
                )));
                $due = static fn (\BcMath\Number $delivered): \BcMath\Number => $delivered->compare($ordered) >= 0 ? $whole : Decimal::round($whole->mul($delivered)->div($ordered, 12), $scale);
                $share = $due($before->add(Decimal::of($line->getQuantity())))->sub($due($before));
                $discounts[$line->getId()->toRfc4122()] = [null, Decimal::format($share->compare(0) > 0 ? $share : Decimal::zero(), 3)];
            }
        }

        return $discounts;
    }

    /**
     * The lines not cancelled delivering each quote line, saved and these notes' own as they stand, in the order their
     * notes were made, then their lines: a revision writes a draft's lines anew, which must not move it among the notes.
     *
     * @param list<DeliveryNote> $notes
     * @param list<Uuid>         $quoteLineIds
     *
     * @return array<string, list<array{string, string}>> place and quantity, by quote line id
     */
    private function sequence(Company $company, array $notes, array $quoteLineIds, ?Uuid $replacing): array
    {
        if ([] === $quoteLineIds) {
            return [];
        }
        $given = [];
        foreach ($notes as $note) {
            foreach ($note->getLines() as $line) {
                $given[$line->getId()->toRfc4122()] = $line;
            }
        }
        $sequence = [];
        foreach ($this->notes->quantitiesDelivering($company->getId(), $quoteLineIds) as $quoteLineId => $lines) {
            foreach ($lines as $line) {
                $id = $line['id']->toRfc4122();
                if (!isset($given[$id]) && !(null !== $replacing && $line['noteId']->equals($replacing))) {
                    $sequence[$quoteLineId][$id] = [self::place($line['noteId'], $line['id']), $line['quantity']];
                }
            }
        }
        foreach ($notes as $note) {
            if (DeliveryNoteStatus::Cancelled === $note->getStatus()) {
                continue;
            }
            foreach ($note->getLines() as $line) {
                $key = $line->getSourceQuoteLineId()?->toRfc4122();
                if (null !== $key && \in_array($key, array_map(static fn (Uuid $id): string => $id->toRfc4122(), $quoteLineIds), true)) {
                    $sequence[$key][$line->getId()->toRfc4122()] = [self::place($replacing ?? $note->getId(), $line->getId()), $line->getQuantity()];
                }
            }
        }

        return array_map(static fn (array $lines): array => array_values($lines), $sequence);
    }

    /** Where a line stands among those delivering its quote line: its note's, then its own, both made in time order. */
    private static function place(Uuid $noteId, Uuid $lineId): string
    {
        return $noteId->toRfc4122().'/'.$lineId->toRfc4122();
    }
}
