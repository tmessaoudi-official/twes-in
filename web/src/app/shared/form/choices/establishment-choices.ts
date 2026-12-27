// SPDX-License-Identifier: AGPL-3.0-or-later

/** An establishment a form may offer, as its own page switches it on and off. */
interface Choosable {
  readonly id: string;
  readonly isActive: boolean;
}

/**
 * The establishments a form offers: those in use, and the one its record already names, switched off since or not. The
 * API refuses any other that is switched off.
 */
export function offeredEstablishments<Row extends Choosable>(
  establishments: readonly Row[],
  keptId: string | null = null,
): readonly Row[] {
  return establishments.filter((row) => row.isActive || row.id === keptId);
}
