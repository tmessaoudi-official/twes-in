<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Application;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Model\Unit;
use App\Module\DeliveryNotes\Domain\Exception\InvalidDeliveryNote;
use App\Module\DeliveryNotes\Domain\ValueObject\DeliveryNoteLineDetails;
use App\Shared\Domain\Service\TypedText;
use BcMath\Number;

/**
 * How much of one line of a document a person asks for, « Livrer une partie » and « Facturer une partie » alike: a
 * quantity as a note's line takes one, above nothing and at most what is left of the line. A refusal names the quantity
 * asked, which the screen says beside its line, never the line of the draft it would have made.
 */
final class AskedQuantity
{
    /**
     * @param string $reason `left_to_deliver` or `left_to_invoice`, said with what is left
     *
     * @return string the quantity, as a line keeps it
     *
     * @throws InvalidDeliveryNote on `quantities[<line id>]`
     */
    public static function of(string $lineId, string $typed, Unit $unit, Number $left, string $reason): string
    {
        $field = "quantities[$lineId]";
        $quantity = TypedText::trimmed($typed);
        $asked = Decimal::written($quantity);
        if (null !== $asked && $asked->compare(0) > 0 && $asked->compare($left) > 0) {
            $left = Decimal::atLeastZero($left);
            throw new InvalidDeliveryNote($field, \sprintf('Only %s of the line %s is left.', Decimal::format($left, DeliveryNoteLineDetails::QUANTITY_DECIMALS), $lineId), $reason, ['quantity' => Decimal::format($left, $unit->getDecimals())]);
        }
        try {
            return DeliveryNoteLineDetails::quantity($quantity, $unit);
        } catch (InvalidDeliveryNote $refused) {
            throw new InvalidDeliveryNote($field, $refused->getMessage(), $refused->reason, $refused->params);
        }
    }
}
