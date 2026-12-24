<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Domain\ValueObject;

use App\Licensing\Domain\Exception\InvalidPayment;
use BcMath\Number;

/** What a company says it paid: how much, how, when, and what names the payment on their side. */
final readonly class DeclaredPayment
{
    public const int NOTE_MAX = 500;
    public const int REFERENCE_MAX = 64;
    private const string AMOUNT = '/^(0|[1-9]\d{0,9})(\.\d{1,3})?$/D';
    private const string CURRENCY = '/^[A-Z]{3}$/D';

    public function __construct(
        /** A decimal string, as every amount in this API. */
        public string $amount,
        public string $currency,
        public PaymentMethod $method,
        /** The day the company says it paid. */
        public \DateTimeImmutable $paidOn,
        /** A receipt number, a transfer reference, a cheque number. */
        public ?string $reference = null,
        public ?string $note = null,
    ) {
        if (1 !== preg_match(self::AMOUNT, $amount) || !is_numeric($amount) || 0 === new Number($amount)->compare(0)) {
            throw new InvalidPayment('amount', 'A decimal amount above zero, with at most three decimals.', 'invalid_amount', ['decimals' => 3]);
        }
        if (1 !== preg_match(self::CURRENCY, $currency)) {
            throw new InvalidPayment('currency', 'An ISO 4217 code.', 'unknown_currency');
        }
        if (null !== $reference && mb_strlen($reference) > self::REFERENCE_MAX) {
            throw new InvalidPayment('reference', \sprintf('At most %d characters.', self::REFERENCE_MAX), 'invalid_text', ['max' => self::REFERENCE_MAX]);
        }
        if (null !== $note && mb_strlen($note) > self::NOTE_MAX) {
            throw new InvalidPayment('note', \sprintf('At most %d characters.', self::NOTE_MAX), 'invalid_text', ['max' => self::NOTE_MAX]);
        }
    }
}
