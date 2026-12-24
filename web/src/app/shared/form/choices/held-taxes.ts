// SPDX-License-Identifier: AGPL-3.0-or-later

import type { FieldOption, FieldValue } from '../form-types';

interface NamedTax {
  readonly id: string;
  readonly name: string;
}

/** The taxes a record's defaults may name: those offered today, and those switched off since, which it may still hold. */
interface TaxChoices {
  readonly taxes: readonly NamedTax[];
  readonly retiredTaxes: readonly NamedTax[];
}

/**
 * The choices of a record's default taxes: the active ones, and each it holds once switched off, marked so. The API lets
 * the record keep that one, so a form without it would take it off at the next save, whatever was changed, unsaid.
 */
export function taxOptions(options: TaxChoices, held: readonly string[]): FieldOption[] {
  return [
    ...options.taxes.map((tax) => ({ value: tax.id, label: tax.name, ownWords: true })),
    ...options.retiredTaxes
      .filter((tax) => held.includes(tax.id))
      .map((tax) => ({
        value: tax.id,
        label: 'form.tax_switched_off',
        params: { tax: tax.name },
      })),
  ];
}

/** The taxes held, in the order the form lists them, those switched off last: a list a person ticked in any order. */
export function heldTaxes(options: TaxChoices, held: FieldValue | undefined): string[] {
  const chosen = Array.isArray(held) ? held : [];
  return [...options.taxes, ...options.retiredTaxes]
    .filter((tax) => chosen.includes(tax.id))
    .map((tax) => tax.id);
}
