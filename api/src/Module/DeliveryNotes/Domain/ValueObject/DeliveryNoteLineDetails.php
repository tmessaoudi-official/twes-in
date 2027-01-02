<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\DeliveryNotes\Domain\ValueObject;

use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Model\Unit;
use App\Fiscal\Domain\ValueObject\TaxKind;
use App\Module\DeliveryNotes\Domain\Exception\InvalidDeliveryNote;
use App\Module\Products\Domain\Model\Product;
use App\Module\Products\Domain\Service\LotCode;
use App\Shared\Domain\Service\TypedText;
use Symfony\Component\Uid\Uuid;

/**
 * One line as it is written: what is delivered, how much of it in which unit, its net unit price and the taxes charged
 * on it. A quantity is positive and never finer than its unit counts (a piece is whole, an hour has two decimals);
 * the quantity is kept with three decimals, the price with four. Only a line tax sits on a line, each at most once.
 */
final readonly class DeliveryNoteLineDetails
{
    public const int DESCRIPTION_MAX = 5000;
    public const int QUANTITY_DECIMALS = 3;
    public const int PRICE_DECIMALS = 4;
    /**
     * A lot or serial as a label carries it: the stock lot's own rule (Inventory's StockLot::CODE), restated here
     * because the inventory reads a delivery note and never the other way round.
     */
    public const int LOT_CODE_MAX = LotCode::MAX;
    private const string QUANTITY = '/^(0|[1-9][0-9]{0,10})(\.[0-9]{1,3})?$/D';
    private const string PRICE = '/^(0|[1-9][0-9]{0,9})(\.[0-9]{1,4})?$/D';

    public string $description;
    public string $quantity;
    public string $unitPriceNet;
    /** The lot or serial handed over (docs/SPEC.md § 7, 2026-09-24 12:40 row 5); null when the line names none. */
    public ?string $lotCode;
    /** @var list<TaxComponent> */
    public array $taxes;

    /**
     * @param list<TaxComponent>        $taxes
     * @param Uuid|null                 $sourceQuoteLineId   the line of the accepted quote it delivers, whose product, unit, price
     *                                                       and taxes it keeps; null for a line of the note's own
     * @param Uuid|null                 $sourceInvoiceLineId the line of the issued invoice whose goods it hands over, already out
     *                                                       of stock and billed; null otherwise
     * @param array<string, ChargedTax> $charged             what that invoice charged of each tax, by the tax's id; a tax it does not
     *                                                       name is written as it stands today
     *
     * @throws InvalidDeliveryNote
     */
    public function __construct(public ?Product $product, string $description, string $quantity, public Unit $unit, string $unitPriceNet, array $taxes, ?string $lotCode = null, public ?Uuid $sourceQuoteLineId = null, public ?Uuid $sourceInvoiceLineId = null, public array $charged = [])
    {
        $description = TypedText::trimmed($description);
        if ('' === $description || mb_strlen($description) > self::DESCRIPTION_MAX) {
            throw new InvalidDeliveryNote('description', \sprintf('A line says what it delivers in 1 to %d characters.', self::DESCRIPTION_MAX), '' === $description ? 'value_required' : 'invalid_text', '' === $description ? [] : ['max' => self::DESCRIPTION_MAX]);
        }
        $this->description = $description;
        $this->quantity = self::quantity(TypedText::trimmed($quantity), $unit);
        $this->unitPriceNet = self::price(TypedText::trimmed($unitPriceNet));

        $ids = [];
        foreach ($taxes as $tax) {
            if (TaxKind::PercentageLine !== $tax->getKind()) {
                throw new InvalidDeliveryNote('taxComponentIds', \sprintf('%s is charged on a document, not on a line.', $tax->getCode()), 'tax_on_document', ['tax' => $tax->getCode()]);
            }
            $id = $tax->getId()->toRfc4122();
            if (isset($ids[$id])) {
                throw new InvalidDeliveryNote('taxComponentIds', \sprintf('A line carries %s once.', $tax->getCode()), 'tax_twice', ['tax' => $tax->getCode()]);
            }
            $ids[$id] = true;
        }
        $this->taxes = $taxes;
        $this->lotCode = self::lotCode($product, $lotCode);
    }

    /** @return array{string|null, string, string, string, string, list<string>, string|null, string|null, string|null} what two lines are compared on */
    public function values(): array
    {
        return [
            $this->product?->getId()->toRfc4122(),
            $this->description,
            $this->quantity,
            $this->unit->getId()->toRfc4122(),
            $this->unitPriceNet,
            \array_map(static fn (TaxComponent $tax): string => $tax->getId()->toRfc4122(), $this->taxes),
            $this->lotCode,
            $this->sourceQuoteLineId?->toRfc4122(),
            $this->sourceInvoiceLineId?->toRfc4122(),
        ];
    }

    /**
     * The quantity as a line keeps it, with three decimals.
     *
     * @throws InvalidDeliveryNote on `quantity`
     */
    public static function quantity(string $quantity, Unit $unit): string
    {
        if (1 !== preg_match(self::QUANTITY, $quantity)) {
            throw new InvalidDeliveryNote('quantity', 'A quantity is a decimal number with at most three decimals.', 'invalid_quantity');
        }
        [$units, $decimals] = [...explode('.', $quantity), ''];
        if ('' === trim($units.$decimals, '0')) {
            throw new InvalidDeliveryNote('quantity', 'A line delivers a positive quantity.', 'quantity_above_zero');
        }
        if (\strlen(rtrim($decimals, '0')) > $unit->getDecimals()) {
            throw new InvalidDeliveryNote('quantity', \sprintf('The unit %s counts with %d decimals.', $unit->getCode(), $unit->getDecimals()), 'quantity_decimals', ['unit' => $unit->getCode(), 'decimals' => $unit->getDecimals()]);
        }

        return $units.'.'.str_pad($decimals, self::QUANTITY_DECIMALS, '0');
    }

    /** @throws InvalidDeliveryNote */
    private static function lotCode(?Product $product, ?string $code): ?string
    {
        $code = TypedText::trimmed($code ?? '');
        if ('' === $code) {
            return null;
        }
        if (!LotCode::namedFor($product)) {
            throw new InvalidDeliveryNote('lotCode', 'A lot or serial is named on a line of a product tracked by one.', 'lot_not_tracked');
        }
        if (!LotCode::isWellFormed($code)) {
            throw new InvalidDeliveryNote('lotCode', \sprintf('A lot code is 1 to %d printable characters without space or accent.', self::LOT_CODE_MAX), 'lot_code', ['max' => self::LOT_CODE_MAX]);
        }

        return $code;
    }

    private static function price(string $price): string
    {
        if (1 !== preg_match(self::PRICE, $price)) {
            throw new InvalidDeliveryNote('unitPriceNet', 'A price is a decimal number from 0 to 9999999999.9999, with at most four decimals.', 'invalid_price');
        }
        [$units, $decimals] = [...explode('.', $price), ''];

        return $units.'.'.str_pad($decimals, self::PRICE_DECIMALS, '0');
    }
}
