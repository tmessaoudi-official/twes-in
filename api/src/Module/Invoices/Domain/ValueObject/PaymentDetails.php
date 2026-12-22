<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Domain\ValueObject;

use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Shared\Domain\Service\TypedText;
use App\Shared\Domain\ValueObject\PaymentMethod;

/**
 * What a payment says: its day, an amount above zero with at most three decimals, how it was paid, a reference and
 * notes. Whether the amount fits the currency and what is due, and whether the day fits the invoice, is the invoice's
 * to say. Empty texts are absent.
 */
final readonly class PaymentDetails
{
    public const int REFERENCE_MAX = 64;
    public const int NOTES_MAX = InvoiceHeader::TEXT_MAX;
    private const string AMOUNT = '/^(0|[1-9][0-9]{0,10})(\.[0-9]{1,3})?$/D';

    public \DateTimeImmutable $date;
    /** Three decimals. */
    public string $amount;
    public ?string $reference;
    public ?string $notes;

    /** @throws InvalidInvoice */
    public function __construct(\DateTimeImmutable $date, string $amount, public PaymentMethod $method, ?string $reference = null, ?string $notes = null)
    {
        $this->date = new \DateTimeImmutable($date->format('Y-m-d'), new \DateTimeZone('UTC'));
        $this->amount = self::amount($amount);
        $this->reference = self::text('reference', $reference, self::REFERENCE_MAX);
        $this->notes = self::text('notes', $notes, self::NOTES_MAX);
    }

    private static function amount(string $amount): string
    {
        $amount = TypedText::trimmed($amount);
        if (1 !== preg_match(self::AMOUNT, $amount)) {
            throw new InvalidInvoice('amount', 'A payment is an amount above 0 with at most three decimals.', 'invalid_amount', ['decimals' => 3]);
        }
        [$units, $decimals] = [...explode('.', $amount), ''];
        $amount = $units.'.'.str_pad($decimals, 3, '0');
        if ('0.000' === $amount) {
            throw new InvalidInvoice('amount', 'A payment is an amount above 0 with at most three decimals.', 'invalid_amount', ['decimals' => 3]);
        }

        return $amount;
    }

    private static function text(string $field, ?string $value, int $max): ?string
    {
        $value = TypedText::trimmed($value ?? '');
        if (mb_strlen($value) > $max) {
            throw new InvalidInvoice($field, \sprintf('At most %d characters.', $max), 'invalid_text', ['max' => $max]);
        }

        return '' === $value ? null : $value;
    }
}
