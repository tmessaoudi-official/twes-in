<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Preset;

/**
 * What a country's law asks an invoice to say of its parties beyond the floor every invoice keeps in code (the seller's
 * legal name, address and city, the customer's address and city, and the registration numbers each identifier requires).
 * A preset may only add to it, each field sourced in docs/fiscal/<CC>.md; the shipped presets add nothing yet.
 */
final readonly class PresetParties
{
    /** The seller's fields a preset may add, as the company profile names them. */
    public const array SELLER_FIELDS = ['postalCode'];
    /** The customer's fields a preset may add, as the customer form names them. */
    public const array CUSTOMER_FIELDS = ['billingPostalCode'];

    /**
     * @param list<string> $seller   of SELLER_FIELDS
     * @param list<string> $customer of CUSTOMER_FIELDS
     */
    public function __construct(
        public array $seller = [],
        public array $customer = [],
    ) {
    }

    public function asksOfSeller(string $field): bool
    {
        return \in_array($field, $this->seller, true);
    }

    public function asksOfCustomer(string $field): bool
    {
        return \in_array($field, $this->customer, true);
    }
}
