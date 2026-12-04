<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Tenancy\Domain\ValueObject;

use App\Shared\Domain\Service\ContactRules;
use App\Shared\Domain\Service\RegistrationNumbers;
use App\Shared\Domain\Service\TypedText;

/**
 * What a company's documents say about it: legal identity, registration numbers, address, contact, banking, VAT regime,
 * whether it opted to pay VAT on the débits or pays the stamp on its declaration (where its preset offers either) and
 * the texts printed at the foot of
 * an invoice (docs/SPEC.md § 4 company). Values are kept without stray spaces and
 * an empty value is no value, so the same profile typed twice compares equal. Which identifiers and regimes a company
 * may carry is its fiscal preset's to say, and is checked by the use case that revises the profile.
 */
final readonly class CompanyProfile
{
    public const string STANDARD_REGIME = 'standard';

    public ?string $legalName;
    public ?string $legalForm;
    /** @var array<string, string> by identifier key, in key order */
    public array $identifiers;
    public ?string $addressLine1;
    public ?string $addressLine2;
    public ?string $postalCode;
    public ?string $city;
    public ?string $email;
    public ?string $phone;
    public ?string $website;
    /** Without spaces, in capitals. */
    public ?string $iban;
    public ?string $bic;
    public string $vatRegime;
    public ?string $invoiceFooterText;
    public ?string $latePenaltyText;
    public bool $vatOnDebits;
    /** Whether the company pays the invoice stamp on its declaration (where its preset words that mention). */
    public bool $stampOnDeclaration;
    /** The authorization to pay it so, as the company writes it (its number and date), when it holds one. */
    public ?string $stampAuthorization;

    /**
     * The same profile carrying these registration numbers, as the preset stores them (`IdentifierRules::normalised`).
     *
     * @param array<string, string> $identifiers
     */
    public function withIdentifiers(array $identifiers): self
    {
        return clone ($this, ['identifiers' => RegistrationNumbers::kept($identifiers)]);
    }

    /** The same profile carrying this phone, as the numbering plans keep it (E.164, or a value kept before them). */
    public function withPhone(?string $phone): self
    {
        return clone ($this, ['phone' => self::text($phone)]);
    }

    /** @param array<string, string|null> $identifiers */
    public function __construct(
        ?string $legalName = null,
        ?string $legalForm = null,
        array $identifiers = [],
        ?string $addressLine1 = null,
        ?string $addressLine2 = null,
        ?string $postalCode = null,
        ?string $city = null,
        ?string $email = null,
        ?string $phone = null,
        ?string $website = null,
        ?string $iban = null,
        ?string $bic = null,
        string $vatRegime = self::STANDARD_REGIME,
        ?string $invoiceFooterText = null,
        ?string $latePenaltyText = null,
        bool $vatOnDebits = false,
        bool $stampOnDeclaration = false,
        ?string $stampAuthorization = null,
    ) {
        $this->legalName = self::text($legalName);
        $this->legalForm = self::text($legalForm);
        $this->identifiers = RegistrationNumbers::kept($identifiers);
        $this->addressLine1 = self::text($addressLine1);
        $this->addressLine2 = self::text($addressLine2);
        $this->postalCode = self::text($postalCode);
        $this->city = self::text($city);
        $this->email = self::text($email);
        $this->phone = self::text($phone);
        $this->website = self::text($website);
        $this->iban = self::code(null === $iban ? null : ContactRules::account($iban));
        $this->bic = self::code($bic);
        $this->vatRegime = TypedText::trimmed($vatRegime);
        $this->invoiceFooterText = self::text($invoiceFooterText);
        $this->latePenaltyText = self::text($latePenaltyText);
        $this->vatOnDebits = $vatOnDebits;
        $this->stampOnDeclaration = $stampOnDeclaration;
        $this->stampAuthorization = self::text($stampAuthorization);
    }

    public function equals(self $other): bool
    {
        return get_object_vars($this) === get_object_vars($other);
    }

    /** @return list<string> the fields whose value differs from the other profile's */
    public function differencesFrom(self $other): array
    {
        $theirs = get_object_vars($other);

        return array_keys(array_filter(get_object_vars($this), static fn (mixed $value, string $field): bool => $value !== $theirs[$field], \ARRAY_FILTER_USE_BOTH));
    }

    private static function text(?string $value): ?string
    {
        $value = null === $value ? '' : TypedText::trimmed($value);

        return '' === $value ? null : $value;
    }

    private static function code(?string $value): ?string
    {
        $value = strtoupper((string) preg_replace('/\s+/u', '', (string) $value));

        return '' === $value ? null : $value;
    }
}
