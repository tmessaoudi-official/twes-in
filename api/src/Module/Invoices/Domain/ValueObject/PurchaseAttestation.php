<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Module\Invoices\Domain\ValueObject;

use App\Module\Invoices\Domain\Exception\InvalidInvoice;
use App\Shared\Domain\Service\TypedText;

/**
 * The attestation a customer buying under a regime that asks one (in Tunisia, VAT suspended) hands its supplier: its
 * number and its day, as the customer's papers write them. Which regimes ask one is the preset's to say; what the
 * invoice prints of it waits on the accountant, so this holds what was typed and nothing more.
 */
final readonly class PurchaseAttestation
{
    public const int NUMBER_MAX = 60;

    public string $number;
    public \DateTimeImmutable $date;

    /** @throws InvalidInvoice */
    public function __construct(string $number, \DateTimeImmutable $date)
    {
        $number = TypedText::trimmed($number);
        if ('' === $number) {
            throw new InvalidInvoice('purchaseAttestationNumber', 'Give the attestation\'s number, or leave the attestation out.', 'value_required');
        }
        if (mb_strlen($number) > self::NUMBER_MAX) {
            throw new InvalidInvoice('purchaseAttestationNumber', \sprintf('At most %d characters.', self::NUMBER_MAX), 'invalid_text', ['max' => self::NUMBER_MAX]);
        }
        $this->number = $number;
        // The day as written on the attestation, whatever zone the moment it came in carried.
        $this->date = new \DateTimeImmutable($date->format('Y-m-d'), new \DateTimeZone('UTC'));
    }

    public function equals(?self $other): bool
    {
        return null !== $other && $this->number === $other->number && $this->date->format('Y-m-d') === $other->date->format('Y-m-d');
    }
}
