<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Licensing\Application;

use Symfony\Component\Uid\Uuid;

/** What a company's owners are told once the operator has decided on the payment they declared. */
final readonly class PaymentDecidedMail
{
    public function __construct(
        public string $to,
        public string $locale,
        public string $companyName,
        public bool $confirmed,
        public string $amount,
        public string $currency,
        /** The currency's decimals, which its amount is written with. */
        public int $scale,
        /** The day the subscription is now paid through, where one was confirmed. */
        public ?string $paidThrough,
        public ?string $note,
        public string $loginUrl,
        /** The reader's order of a day and way of writing a number (`presentation.*-format`), `auto` for their language's. */
        public string $dateFormat = 'auto',
        public string $numberFormat = 'auto',
        /** The company the mail is about, whose wording it takes (« Textes »). */
        public ?Uuid $companyId = null,
    ) {
    }
}
