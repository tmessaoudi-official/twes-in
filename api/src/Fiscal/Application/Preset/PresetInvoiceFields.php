<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\Preset;

/**
 * What a country's law adds to an invoice beyond what every invoice says, as its preset declares it: whether an invoice
 * states the category of its operations (goods, services or both), and the mention it prints when the company opted to
 * pay VAT on the débits, whose presence is also what offers a company that option. A preset that declares neither
 * leaves both out, so issuing there stores and prints neither. Which invoices print the mention is the preset's too:
 * every invoice of a company that opted, or only those whose operations include services. So is the mention of a stamp
 * paid on declaration, with and without the company's authorization, whose presence offers that choice the same way, and
 * whether an invoice states the provision exempting a sale, which a company writes on its VAT at 0 %.
 */
final readonly class PresetInvoiceFields
{
    /** Every invoice of a company that opted prints the mention, whatever its operations. */
    public const string EVERY_INVOICE = 'every_invoice';
    /** Only an invoice whose operations include services prints it; one whose operations are not known yet does not. */
    public const string SERVICES_ONLY = 'services_only';

    public function __construct(
        public bool $operationCategory = false,
        public ?string $vatOnDebitsMentionKey = null,
        public string $vatOnDebitsMentionScope = self::EVERY_INVOICE,
        public ?string $stampOnDeclarationMentionKey = null,
        public ?string $stampOnDeclarationAuthorizedMentionKey = null,
        public bool $exemptionMentions = false,
    ) {
    }

    /**
     * Whether an invoice of a company that opted prints the mention.
     *
     * @param bool|null $includesServices whether its operations include services; null when not known yet
     */
    public function printsVatOnDebitsMention(?bool $includesServices): bool
    {
        return null !== $this->vatOnDebitsMentionKey && (self::EVERY_INVOICE === $this->vatOnDebitsMentionScope || true === $includesServices);
    }

    public function offersVatOnDebits(): bool
    {
        return null !== $this->vatOnDebitsMentionKey;
    }

    /**
     * Whether a company may say it pays the stamp on declaration, which every invoice of it then says (docs/fiscal/TN.md
     * § 4, CDET art. 127): only where the preset words that mention, with and without an authorization.
     */
    public function offersStampOnDeclaration(): bool
    {
        return null !== $this->stampOnDeclarationMentionKey;
    }
}
