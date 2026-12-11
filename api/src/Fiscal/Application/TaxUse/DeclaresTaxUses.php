<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * SPDX-FileCopyrightText: Takieddine MESSAOUDI
 */

declare(strict_types=1);

namespace App\Fiscal\Application\TaxUse;

use App\Tenancy\Domain\Model\Company;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * What a module still has to issue that carries a tax: a change to the tax, to the company's regime or to a customer's
 * says how many such documents it reaches before it is saved. A document counts when the change reaches it at issue:
 * a draft that takes its taxes anew when issued, sent or validated, or a model copied with today's taxes. Each module
 * answers for its own documents, in its own `Infrastructure/Fiscal/`; `TaxUseCatalogue` asks the ones switched on.
 */
#[AutoconfigureTag('app.fiscal.tax_uses')]
interface DeclaresTaxUses
{
    /** A stable name, unique among the declarations. */
    public function key(): string;

    /** The module whose switch gates the count; null for a core subject. */
    public function module(): ?string;

    /** What a reader must hold to be told the count: reading the documents counted. */
    public function permission(): string;

    /** @return list<string> the kinds of document counted, each `<subject>.<state>` */
    public function kinds(): array;

    /** @return list<string> every column it reads a tax of, as `table.column`, which the schema's coverage holds to */
    public function holders(): array;

    /** The company's documents of this kind carrying any of the taxes, each counted once however many lines carry them. */
    public function count(string $kind, Company $company, TaxUses $uses): int;
}
