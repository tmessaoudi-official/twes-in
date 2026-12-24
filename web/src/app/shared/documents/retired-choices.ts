// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The units and the taxes a document's lines may name: those offered today, and those switched off since, which a line
 * written before keeps. Only today's are offered to a new line; a name, a unit's decimals and a line's own choices are
 * read among them all, or an old document would show its quantities without a unit and its amounts without their tax.
 */
export interface LineChoices<Unit, Tax> {
  readonly units: readonly Unit[];
  readonly retiredUnits: readonly Unit[];
  readonly taxes: readonly Tax[];
  readonly retiredTaxes: readonly Tax[];
}

export function everyUnit<Unit>(
  options: Pick<LineChoices<Unit, never>, 'units' | 'retiredUnits'>,
): Unit[] {
  return [...options.units, ...options.retiredUnits];
}

export function everyTax<Tax>(
  options: Pick<LineChoices<never, Tax>, 'taxes' | 'retiredTaxes'>,
): Tax[] {
  return [...options.taxes, ...options.retiredTaxes];
}
