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
use BcMath\Number;
use Symfony\Component\Uid\Uuid;

/**
 * The discount each line of a note delivering an accepted quote carries, so the note reads what the customer accepted. A
 * note validated or cancelled keeps its own on its lines, and says that whatever stands beside it. A draft's is worked out
 * as it is read: a rate is the quote line's rate; an amount is shared by quantity (`DiscountShare`) among the drafts in
 * the order they were made, then their lines, once the notes that keep a share have theirs, the line that completes the
 * quote line giving what is left of it. The invoices share the amount in the order they bill it (`QuoteDiscounts`), which
 * is the same when notes are invoiced in turn. Reads, never locks: as many queries whatever the number of notes.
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
        $discounts = [];
        $sources = [];
        foreach ($notes as $note) {
            foreach ($note->getLines() as $line) {
                $source = $line->getSourceQuoteLineId();
                if ($line->keepsDiscount()) {
                    $discounts[$line->getId()->toRfc4122()] = [$line->getDiscountRate(), $line->getDiscountAmount()];
                } elseif (null !== $source) {
                    $sources[$source->toRfc4122()] = $source;
                }
            }
        }
        if ([] === $sources) {
            return $discounts;
        }
        $quoteLines = [];
        foreach ($this->quotes->ofLines($company, array_values($sources), false) as $quote) {
            foreach ($quote->lines as $quoteLine) {
                $quoteLines[$quoteLine->id->toRfc4122()] = $quoteLine;
            }
        }
        $scale = $this->scales->of($company->getCurrency());
        $shares = $this->shares($company, $notes, $quoteLines, $sources, $replacing, $scale);
        foreach ($notes as $note) {
            foreach ($note->getLines() as $line) {
                $id = $line->getId()->toRfc4122();
                $quoteLine = $quoteLines[$line->getSourceQuoteLineId()?->toRfc4122() ?? ''] ?? null;
                if (isset($discounts[$id]) || null === $quoteLine) {
                    continue;
                }
                if (null !== $quoteLine->discountRate) {
                    $discounts[$id] = [$quoteLine->discountRate, null];
                } elseif (null !== $quoteLine->discountAmount && 0 !== Decimal::of($quoteLine->discountAmount)->compare(0)) {
                    // A cancelled note that kept nothing is no part of the sharing: it says what it would have given alone.
                    $share = $shares[$id] ?? DiscountShare::of(Decimal::of($quoteLine->discountAmount), Decimal::of($quoteLine->quantity), Decimal::zero(), Decimal::zero(), $line->getQuantity(), $line->getUnitPriceNet(), $scale);
                    $discounts[$id] = [null, Decimal::format($share, 3)];
                }
            }
        }

        return $discounts;
    }

    /**
     * What each line not cancelled that keeps no share gives of its quote line's amount, by line id: the kept shares are
     * given first, then the lines take theirs in their order.
     *
     * @param list<DeliveryNote>                $notes
     * @param array<string, QuoteLineToDeliver> $quoteLines
     * @param array<string, Uuid>               $sources    the quote lines to share, by id
     *
     * @return array<string, Number>
     */
    private function shares(Company $company, array $notes, array $quoteLines, array $sources, ?Uuid $replacing, int $scale): array
    {
        $shared = array_filter($sources, static function (string $key) use ($quoteLines): bool {
            $quoteLine = $quoteLines[$key] ?? null;

            return null !== $quoteLine && null === $quoteLine->discountRate && null !== $quoteLine->discountAmount && 0 !== Decimal::of($quoteLine->discountAmount)->compare(0);
        }, \ARRAY_FILTER_USE_KEY);
        $shares = [];
        foreach ($this->sequence($company, $notes, $shared, $replacing) as $key => $lines) {
            $quoteLine = $quoteLines[$key];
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
                    $shares[$id] = DiscountShare::of(Decimal::of((string) $quoteLine->discountAmount), Decimal::of($quoteLine->quantity), $before, $given, $quantity, $unitPrice, $scale);
                    $before = $before->add(Decimal::of($quantity));
                    $given = $given->add($shares[$id]);
                }
            }
        }

        return $shares;
    }

    /**
     * The lines not cancelled delivering each quote line, saved and these notes' own as they stand, in the order their
     * notes were made, then their lines: a revision writes a draft's lines anew, which must not move it among the notes.
     *
     * @param list<DeliveryNote>  $notes
     * @param array<string, Uuid> $quoteLineIds
     *
     * @return array<string, array<string, array{string, string, string, string|null}>> place, quantity, price and share
     *                                                                                  kept, by line id, by quote line id
     */
    private function sequence(Company $company, array $notes, array $quoteLineIds, ?Uuid $replacing): array
    {
        if ([] === $quoteLineIds) {
            return [];
        }
        $given = [];
        foreach ($notes as $note) {
            foreach ($note->getLines() as $line) {
                $given[$line->getId()->toRfc4122()] = true;
            }
        }
        $sequence = [];
        foreach ($this->notes->quantitiesDelivering($company->getId(), array_values($quoteLineIds)) as $quoteLineId => $lines) {
            foreach ($lines as $line) {
                $id = $line['id']->toRfc4122();
                if (!isset($given[$id]) && !(null !== $replacing && $line['noteId']->equals($replacing))) {
                    $sequence[$quoteLineId][$id] = [self::place($line['noteId'], $line['id']), $line['quantity'], $line['unitPriceNet'], $line['discountAmount']];
                }
            }
        }
        foreach ($notes as $note) {
            if (DeliveryNoteStatus::Cancelled === $note->getStatus()) {
                continue;
            }
            foreach ($note->getLines() as $line) {
                $key = $line->getSourceQuoteLineId()?->toRfc4122();
                if (null !== $key && isset($quoteLineIds[$key])) {
                    $sequence[$key][$line->getId()->toRfc4122()] = [self::place($replacing ?? $note->getId(), $line->getId()), $line->getQuantity(), $line->getUnitPriceNet(), $line->getDiscountAmount()];
                }
            }
        }

        return array_map(static function (array $lines): array {
            uasort($lines, static fn (array $one, array $other): int => strcmp($one[0], $other[0]));

            return $lines;
        }, $sequence);
    }

    /** Where a line stands among those delivering its quote line: its note's, then its own, both made in time order. */
    private static function place(Uuid $noteId, Uuid $lineId): string
    {
        return $noteId->toRfc4122().'/'.$lineId->toRfc4122();
    }
}
