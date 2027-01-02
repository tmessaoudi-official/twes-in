<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Quotes\Domain\ValueObject;

use App\Fiscal\Domain\Calculation\Decimal;
use App\Fiscal\Domain\Model\TaxComponent;
use App\Fiscal\Domain\Model\Unit;
use App\Fiscal\Domain\ValueObject\TaxKind;
use App\Module\Products\Domain\Model\Product;
use App\Module\Quotes\Domain\Exception\InvalidQuote;
use App\Shared\Domain\Service\TypedText;

/**
 * One line as it is written, the way an invoice line is, since an accepted quote becomes one: what is offered, how
 * much of it in which unit, its net unit price, a discount reducing its tax base, as a rate or as the line's whole amount
 * but never both, and the taxes charged on it. A
 * quantity is positive and never finer than its unit counts; it is kept with three decimals, the price with four, the
 * discount as a percentage with three. Only a line tax sits on a line, each at most once.
 */
final readonly class QuoteLineDetails
{
    public const int DESCRIPTION_MAX = 5000;
    public const int QUANTITY_DECIMALS = 3;
    public const int PRICE_DECIMALS = 4;
    private const string QUANTITY = '/^(0|[1-9][0-9]{0,10})(\.[0-9]{1,3})?$/D';
    private const string PRICE = '/^(0|[1-9][0-9]{0,9})(\.[0-9]{1,4})?$/D';
    private const string RATE = '/^(0|[1-9][0-9]{0,2})(\.[0-9]{1,3})?$/D';
    private const string AMOUNT = '/^(0|[1-9][0-9]{0,10})(\.[0-9]{1,3})?$/D';

    public string $description;
    public string $quantity;
    public string $unitPriceNet;
    /** A percentage with three decimals; null for no discount, or one given as an amount. */
    public ?string $discountRate;
    /** The line's whole discount as an amount, with three decimals; the quote checks its currency's scale and the line. */
    public ?string $discountAmount;
    /** @var list<TaxComponent> */
    public array $taxes;

    /**
     * @param list<TaxComponent> $taxes
     * @param string|null        $discountAmount the line's whole discount as an amount, in place of a rate; blank or null for none
     *
     * @throws InvalidQuote
     */
    public function __construct(public ?Product $product, string $description, string $quantity, public Unit $unit, string $unitPriceNet, ?string $discountRate, array $taxes, ?string $discountAmount = null)
    {
        $description = TypedText::trimmed($description);
        if ('' === $description || mb_strlen($description) > self::DESCRIPTION_MAX) {
            throw new InvalidQuote('description', \sprintf('A line says what it offers in 1 to %d characters.', self::DESCRIPTION_MAX), '' === $description ? 'value_required' : 'invalid_text', '' === $description ? [] : ['max' => self::DESCRIPTION_MAX]);
        }
        $this->description = $description;
        $this->quantity = self::quantity(TypedText::trimmed($quantity), $unit);
        $this->unitPriceNet = self::price(TypedText::trimmed($unitPriceNet));
        $this->discountRate = self::rate(TypedText::trimmed($discountRate ?? ''));
        $this->discountAmount = self::amount(TypedText::trimmed($discountAmount ?? ''));
        if (null !== $this->discountRate && null !== $this->discountAmount) {
            throw new InvalidQuote('discountAmount', 'A line\'s discount is a rate or an amount, not both.', 'discount_rate_or_amount');
        }

        $ids = [];
        foreach ($taxes as $tax) {
            if (TaxKind::PercentageLine !== $tax->getKind()) {
                throw new InvalidQuote('taxComponentIds', \sprintf('%s is charged on a document, not on a line.', $tax->getCode()), 'tax_on_document', ['tax' => $tax->getCode()]);
            }
            $id = $tax->getId()->toRfc4122();
            if (isset($ids[$id])) {
                throw new InvalidQuote('taxComponentIds', \sprintf('A line carries %s once.', $tax->getCode()), 'tax_twice', ['tax' => $tax->getCode()]);
            }
            $ids[$id] = true;
        }
        $this->taxes = $taxes;
    }

    /** @return array{string|null, string, string, string, string, string|null, list<string>, string|null} what two lines are compared on */
    public function values(): array
    {
        return [
            $this->product?->getId()->toRfc4122(),
            $this->description,
            $this->quantity,
            $this->unit->getId()->toRfc4122(),
            $this->unitPriceNet,
            $this->discountRate,
            \array_map(static fn (TaxComponent $tax): string => $tax->getId()->toRfc4122(), $this->taxes),
            $this->discountAmount,
        ];
    }

    private static function quantity(string $quantity, Unit $unit): string
    {
        if (1 !== preg_match(self::QUANTITY, $quantity)) {
            throw new InvalidQuote('quantity', 'A quantity is a decimal number with at most three decimals.', 'invalid_quantity');
        }
        [$units, $decimals] = [...explode('.', $quantity), ''];
        if ('' === trim($units.$decimals, '0')) {
            throw new InvalidQuote('quantity', 'A line offers a positive quantity.', 'quantity_above_zero');
        }
        if (\strlen(rtrim($decimals, '0')) > $unit->getDecimals()) {
            throw new InvalidQuote('quantity', \sprintf('The unit %s counts with %d decimals.', $unit->getCode(), $unit->getDecimals()), 'quantity_decimals', ['unit' => $unit->getCode(), 'decimals' => $unit->getDecimals()]);
        }

        return $units.'.'.str_pad($decimals, self::QUANTITY_DECIMALS, '0');
    }

    private static function price(string $price): string
    {
        if (1 !== preg_match(self::PRICE, $price)) {
            throw new InvalidQuote('unitPriceNet', 'A price is a decimal number from 0 to 9999999999.9999, with at most four decimals.', 'invalid_price');
        }
        [$units, $decimals] = [...explode('.', $price), ''];

        return $units.'.'.str_pad($decimals, self::PRICE_DECIMALS, '0');
    }

    /** @throws InvalidQuote */
    private static function amount(string $amount): ?string
    {
        if ('' === $amount) {
            return null;
        }
        if (1 !== preg_match(self::AMOUNT, $amount)) {
            throw new InvalidQuote('discountAmount', 'A discount amount is a decimal number from 0 with at most three decimals.', 'invalid_discount', ['decimals' => 3]);
        }

        return Decimal::format(Decimal::of($amount), 3);
    }

    private static function rate(string $rate): ?string
    {
        if ('' === $rate) {
            return null;
        }
        if (1 !== preg_match(self::RATE, $rate) || Decimal::of($rate)->compare(100) > 0) {
            throw new InvalidQuote('discountRate', 'A discount is a percentage from 0 to 100 with at most three decimals.', 'invalid_rate');
        }

        return Decimal::format(Decimal::of($rate), 3);
    }
}
