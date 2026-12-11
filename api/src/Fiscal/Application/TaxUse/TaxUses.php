<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\TaxUse;

use App\Fiscal\Domain\ValueObject\TaxFamily;
use Symfony\Component\Uid\Uuid;

/**
 * Which taxes a change touches: a document carries them when one of its taxes, on a line or on the document, is one of
 * these components or of one of these families; with a customer, only that customer's documents.
 */
final readonly class TaxUses
{
    /**
     * @param list<Uuid>      $components
     * @param list<TaxFamily> $families
     */
    public function __construct(public array $components = [], public array $families = [], public ?Uuid $customerId = null)
    {
    }

    public static function ofComponent(Uuid $componentId): self
    {
        return new self([$componentId]);
    }

    /** @param list<TaxFamily> $families */
    public static function ofFamilies(array $families, ?Uuid $customerId = null): self
    {
        return new self([], $families, $customerId);
    }

    /** Nothing to look for: no document carries an empty set. */
    public function isEmpty(): bool
    {
        return [] === $this->components && [] === $this->families;
    }

    /** @return list<string> */
    public function componentIds(): array
    {
        return array_map(static fn (Uuid $id): string => $id->toRfc4122(), $this->components);
    }

    /** @return list<string> */
    public function familyValues(): array
    {
        return array_map(static fn (TaxFamily $family): string => $family->value, $this->families);
    }
}
