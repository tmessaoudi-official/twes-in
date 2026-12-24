// SPDX-License-Identifier: AGPL-3.0-or-later

import { minus } from '../shared/documents/per-unit';
import { typedText } from '../shared/form/typed-text';
import { addCount } from '../shared/scan/scan-lines';
import { QUANTITY_PATTERN } from './inventory-forms';
import type {
  CountContext,
  SharedLocationCode,
  StockLocationRow,
  StockMovementInput,
  StockProductOption,
} from './inventory-types';
import { sumQuantities } from './stock-quantities';

/**
 * One product — or one lot of a tracked product — counted at a location in count mode (docs/SPEC.md § 7, 2026-09-23
 * slice 8): what a scan named, where it was found, and how many, which a person may correct by hand.
 */
export interface CountLine {
  readonly productId: string;
  readonly reference: string;
  readonly name: string;
  readonly unitDecimals: number;
  readonly tracking: StockProductOption['tracking'];
  /** The lot or serial number, from the label or typed; empty for an untracked product. */
  readonly lotCode: string;
  /** A decimal string, as the API takes a quantity. */
  readonly counted: string;
  /** Where it was found: the location being counted when it was scanned, and where it is recorded. */
  readonly locationId: string;
}

/** The sheet after a scan, and each line the scan changed with what it was, none for a new one, to take it back whole. */
export interface Counted {
  readonly lines: readonly CountLine[];
  readonly landed: readonly {
    readonly now: CountLine;
    readonly before: CountLine | undefined;
  }[];
}

/**
 * A scan onto the sheet at the location being counted: the same product and lot there counts on, as a till does;
 * anything else, the same product found at another location included, is a line of its own. A product followed piece by
 * piece counts one a line, since each piece has its number: scanned by a code that names none, every piece takes a line
 * asking for it, the first on a line still waiting for its count.
 */
export function countLine(
  lines: readonly CountLine[],
  product: StockProductOption,
  lotCode: string,
  pieces: number,
  locationId: string,
): Counted {
  const serial = product.tracking === 'serial';
  const nameless = serial && lotCode === '';
  const each = serial ? 1 : pieces;
  const held = lines.find(
    (line) =>
      line.productId === product.id &&
      typedText(line.lotCode) === lotCode &&
      line.locationId === locationId &&
      (!nameless || typedText(line.counted) === ''),
  );
  const added = { ...askedLine(product, lotCode, locationId), counted: String(each) };
  const more = Array.from(
    { length: (nameless ? pieces : 1) - (held === undefined ? 0 : 1) },
    () => ({
      ...added,
    }),
  );
  const news = more.map((now) => ({ now, before: undefined }));
  if (held === undefined) return { lines: [...lines, ...more], landed: news };
  const counted = { ...held, counted: addCount(held.counted, each) };
  return {
    lines: [...lines.map((line) => (line === held ? counted : line)), ...more],
    landed: [{ now: counted, before: held }, ...news],
  };
}

/**
 * A line a screen asked to count, « Sous zéro » on « À surveiller »: the product (and its lot) at that place, its count
 * left empty for what is really there.
 */
export function askedLine(
  product: StockProductOption,
  lotCode: string,
  locationId: string,
): CountLine {
  return {
    productId: product.id,
    reference: product.reference,
    name: product.name,
    unitDecimals: product.unitDecimals,
    tracking: product.tracking,
    lotCode,
    counted: '',
    locationId,
  };
}

/** The address a location's label carries (slice 8b): `…/stock/locations/<id>`. */
const LOCATION_ADDRESS =
  /\/stock\/locations\/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i;

/**
 * The location a scan names, or that its code names one in several establishments and none of them is in hand, or that
 * its label is of a place the company does not have: deleted since, or another company's; or that what decides it, the
 * places or the company's choice for a shared code, is not read.
 */
export type ScannedLocation =
  | { readonly kind: 'found'; readonly id: string }
  | { readonly kind: 'ambiguous' }
  | { readonly kind: 'unknown' }
  | { readonly kind: 'unread' };

/** What a scan answers while the places, or the company's choice for a code several share, are not read. */
export const PLACES_UNREAD = { kind: 'refused', key: 'count_sheet.places_unread' } as const;

/**
 * The location a scan names: the address its label carries, or its code as the store numbers it, exactly as written.
 * A code is used once per establishment, so one used in several is the one in the establishment of the place `near`,
 * the place already in hand; none there, or where the company asks for the label whenever a code is shared
 * (`shared` « label »), it is ambiguous, and only the label says which; while that choice is not read (null), no place
 * is guessed. A label of a place the company does not have is unknown, once its places are read: every company has one,
 * so none held is none read. Null for anything else, such as a product's code.
 */
export function locationScanned(
  code: string,
  locations: readonly StockLocationRow[],
  near: string | null,
  shared: SharedLocationCode | null,
): ScannedLocation | null {
  const address = LOCATION_ADDRESS.exec(typedText(code));
  if (address) {
    const found = locations.find(
      (location) => location.id.toLowerCase() === address[1].toLowerCase(),
    );
    if (found) return { kind: 'found', id: found.id };
    return { kind: locations.length === 0 ? 'unread' : 'unknown' };
  }
  const named = locations.filter((location) => location.code === typedText(code));
  if (named.length <= 1) return named[0] ? { kind: 'found', id: named[0].id } : null;
  if (shared === null) return { kind: 'unread' };
  if (shared === 'label') return { kind: 'ambiguous' };
  const establishment = locations.find((location) => location.id === near)?.establishmentId;
  const here = named.find((location) => location.establishmentId === establishment);
  return here ? { kind: 'found', id: here.id } : { kind: 'ambiguous' };
}

const QUANTITY = new RegExp(`^(?:${QUANTITY_PATTERN})$`);

/** Whether a line can be recorded: where it was found, a whole count the API takes, and a tracked product's lot. */
export function readyToRecord(line: CountLine): boolean {
  return (
    line.locationId !== '' &&
    QUANTITY.test(typedText(line.counted)) &&
    (line.tracking === 'none' || typedText(line.lotCode) !== '')
  );
}

/**
 * The lines naming one lot or serial number twice at a place, which a lot typed by hand can bring about: each count
 * says all that is there, so of two of them the last would stand for both and the rest of the goods would vanish.
 */
export function repeatedLines(lines: readonly CountLine[]): ReadonlySet<CountLine> {
  const byLot = new Map<string, CountLine[]>();
  for (const line of lines) {
    const lot = typedText(line.lotCode);
    if (line.tracking === 'none' || lot === '') continue;
    const key = JSON.stringify([line.productId, line.locationId, lot]);
    byLot.set(key, [...(byLot.get(key) ?? []), line]);
  }
  return new Set([...byLot.values()].filter((same) => same.length > 1).flat());
}

/** The lines as the count movements the API records, one per line, each at the location it was found. */
export function countInputs(lines: readonly CountLine[]): StockMovementInput[] {
  return lines.map((line) => ({
    operation: 'count',
    productId: line.productId,
    locationId: line.locationId,
    quantity: typedText(line.counted),
    ...(typedText(line.lotCode) === '' ? {} : { lotCode: typedText(line.lotCode) }),
  }));
}

/** The sheet by location, in the order the locations were first counted; each line keeps its place on the sheet. */
export function countGroups(
  lines: readonly CountLine[],
): { locationId: string; entries: { line: CountLine; index: number }[] }[] {
  const groups = new Map<string, { line: CountLine; index: number }[]>();
  lines.forEach((line, index) => {
    const entries = groups.get(line.locationId) ?? [];
    entries.push({ line, index });
    groups.set(line.locationId, entries);
  });
  return [...groups].map(([locationId, entries]) => ({ locationId, entries }));
}

/** What a count at one place would change, said on its line before anything is recorded. */
export interface CountEffect {
  /** What is recorded there now: of the lot named, else of every lot there. */
  readonly expected: string;
  /** The count less what is expected, signed; null while the count is not a quantity yet. */
  readonly difference: string | null;
  readonly direction: 'up' | 'down' | 'same' | null;
  /** The product's stock at every other place that holds some, its lots together. */
  readonly elsewhere: readonly { readonly locationId: string; readonly quantity: string }[];
  /**
   * Nothing of the product is recorded at this place and it is not the product's home, while the product is kept
   * elsewhere: recording adds the count here and takes nothing from where it was. Said, never refused, since finding
   * goods in a new place is a real count.
   */
  readonly stray: boolean;
  /** Where the product lives, which a stray count names. */
  readonly homeLocationIds: readonly string[];
  /** The lot a count would open, the product never having had it; null when the lot is known or none is named. */
  readonly newLot: string | null;
}

/** What is counted, where, and of which lot. */
export interface Counting {
  readonly locationId: string;
  readonly lotCode: string;
  readonly counted: string;
  readonly tracking: StockProductOption['tracking'];
}

/**
 * What a count would change, from what the API says of the product: what is expected here, the difference, what is
 * elsewhere, and whether the place or the lot is new to the product. Null while there is no place to say it of. The lot
 * is matched exactly as the API keeps it, its typed ends trimmed and nothing folded.
 */
export function countEffect(
  context: CountContext,
  locations: readonly StockLocationRow[],
  counting: Counting,
): CountEffect | null {
  const place = counting.locationId;
  if (place === '') return null;
  const lot = counting.tracking === 'none' ? '' : typedText(counting.lotCode);
  const here = context.places.filter((row) => row.locationId === place);
  const expected = sumQuantities(
    here.filter((row) => lot === '' || row.lotCode === lot).map((row) => row.quantity),
  );
  const counted = typedText(counting.counted);
  const difference = QUANTITY.test(counted) ? minus(counted, expected) : null;

  const totals = new Map<string, string[]>();
  for (const row of context.places) {
    if (row.locationId === place) continue;
    totals.set(row.locationId, [...(totals.get(row.locationId) ?? []), row.quantity]);
  }
  const elsewhere = [...totals]
    .map(([locationId, quantities]) => ({ locationId, quantity: sumQuantities(quantities) }))
    .filter((each) => !isNought(each.quantity));

  const heldHere = !isNought(sumQuantities(here.map((row) => row.quantity)));
  const stray =
    !heldHere &&
    !atHome(place, context.homeLocationIds, locations) &&
    (elsewhere.length > 0 || context.homeLocationIds.length > 0);
  const newLot = lot !== '' && !context.places.some((row) => row.lotCode === lot) ? lot : null;

  return {
    expected,
    difference,
    direction: difference === null ? null : directionOf(difference),
    elsewhere,
    stray,
    homeLocationIds: context.homeLocationIds,
    newLot,
  };
}

/** Whether a place is one the product lives at, or under one: a rack answers for its bins. */
function atHome(
  place: string,
  homes: readonly string[],
  locations: readonly StockLocationRow[],
): boolean {
  const parents = new Map(locations.map((location) => [location.id, location.parentId]));
  const seen = new Set<string>();
  for (let at: string | null | undefined = place; at; at = parents.get(at)) {
    if (homes.includes(at)) return true;
    if (seen.has(at)) return false;
    seen.add(at);
  }
  return false;
}

function isNought(quantity: string): boolean {
  return /^-?0*(?:\.0*)?$/.test(quantity);
}

function directionOf(difference: string): 'up' | 'down' | 'same' {
  if (isNought(difference)) return 'same';
  return difference.startsWith('-') ? 'down' : 'up';
}
