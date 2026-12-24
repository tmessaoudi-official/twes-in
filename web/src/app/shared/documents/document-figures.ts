// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, InjectionToken, inject, linkedSignal, type Signal } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { debounceTime, from, map, of, switchMap } from 'rxjs';

/** One line as the calculator works it out: what it is before any discount, after its own, and what it adds. */
export interface LineFigures {
  /** Quantity × price. */
  readonly amount: string;
  readonly discount: string;
  readonly net: string;
  /** Its share of the document discount. */
  readonly documentDiscount: string;
  /** Each of its taxes, as this line carries it: its share of the document's, so they add up to it. */
  readonly taxes: readonly {
    readonly code: string;
    readonly base: string;
    readonly amount: string;
  }[];
  /** What the line adds to the document, tax included. */
  readonly total: string;
}

export interface RatedFigure {
  readonly code: string;
  readonly rate: string;
  readonly base: string;
  readonly amount: string;
}

/**
 * Why a document's figures leave out a fixed charge or a withholding chosen on it, as the API says: on a credit note, the
 * one completing its invoice gives it back, the country keeps it with the invoice, or the invoice never charged it; on an
 * invoice, it comes to less than the withholding's threshold.
 */
export type ChargeLeftOutReason =
  'given_back_by_completing_note' | 'kept' | 'not_charged' | 'below_threshold';

export interface ChargeLeftOut {
  readonly code: string;
  readonly reason: ChargeLeftOutReason;
}

/**
 * What a document with lines comes to while it is typed, as the API's one calculator works it out. A line the preview
 * could not include yet, one still missing what it needs, is null at its position.
 */
export interface DocumentFigures {
  readonly lines: readonly (LineFigures | null)[];
  readonly subtotalNet: string;
  readonly documentDiscount: string;
  /** What the line discounts and the document discount take off together. */
  readonly savings: string;
  readonly totalNet: string;
  readonly taxes: readonly RatedFigure[];
  readonly totalTax: string;
  readonly fixedTaxes: readonly { readonly code: string; readonly amount: string }[];
  readonly total: string;
  readonly withholdings: readonly RatedFigure[];
  /** The total less what is withheld at source. */
  readonly netToPay: string;
  /** Each fixed charge chosen that the figures leave out, with why; only a credit note leaves one out. */
  readonly chargesLeftOut: readonly ChargeLeftOut[];
}

/**
 * A line as a preview answers it: its figures and the position, among the lines sent, of the one it was worked out
 * from; null for a line the document adds itself, such as the deposit lines a credit note of a whole invoice gives back.
 */
export interface SentLineFigures extends LineFigures {
  readonly sentFrom: number | null;
}

/** What the API answers to a preview, before it is read: its OpenAPI type is named after each document. */
export interface PreviewBody {
  lines?: SentLineFigures[];
  subtotalNet?: string;
  documentDiscount?: string;
  savings?: string;
  totalNet?: string;
  taxes?: RatedFigure[];
  totalTax?: string;
  fixedTaxes?: { code: string; amount: string }[];
  total?: string;
  withholdings?: RatedFigure[];
  netToPay?: string;
  chargesLeftOut?: ChargeLeftOut[];
}

/**
 * An amount shown as taken off. A credit note carries its sign on every figure, its discounts and withholdings
 * included, so putting a minus in front of one would print two.
 */
export function negated(amount: string): string {
  return amount.startsWith('-') ? amount.slice(1) : `-${amount}`;
}

/**
 * Whether the discounts take anything off: a credit note's carry its sign, so they never read as saved, and an invoice
 * issued before the figure was kept has none.
 */
export function savesSomething(savings: string | null): savings is string {
  return savings !== null && !savings.startsWith('-') && /[1-9]/.test(savings);
}

/**
 * Reads a preview's answer; a line worked out from the one sent `i`th lands on row `positions[i]`, the others stay
 * null. The API says which line each was sent from, as a credit note may keep its lines otherwise than they were sent:
 * one giving back part of an invoice leaves the deposit lines out, one giving it all back adds them.
 */
export function toDocumentFigures(
  body: PreviewBody,
  positions: readonly number[],
  count: number,
): DocumentFigures {
  const lines: (LineFigures | null)[] = Array.from({ length: count }, () => null);
  for (const { sentFrom, ...line } of body.lines ?? []) {
    const at = sentFrom === null ? undefined : positions[sentFrom];
    if (at !== undefined && at < count) lines[at] = line;
  }
  return {
    lines,
    subtotalNet: body.subtotalNet ?? '0',
    documentDiscount: body.documentDiscount ?? '0',
    savings: body.savings ?? '0',
    totalNet: body.totalNet ?? '0',
    taxes: body.taxes ?? [],
    totalTax: body.totalTax ?? '0',
    fixedTaxes: body.fixedTaxes ?? [],
    total: body.total ?? '0',
    withholdings: body.withholdings ?? [],
    netToPay: body.netToPay ?? '0',
    chargesLeftOut: body.chargesLeftOut ?? [],
  };
}

/**
 * How long typing rests before the figures are asked for: long enough that a number typed is not asked digit by
 * digit, short enough that the figures follow the hand.
 */
export const PREVIEW_DELAY = new InjectionToken<number>('PREVIEW_DELAY', {
  providedIn: 'root',
  factory: () => 250,
});

/**
 * A document's figures as it is typed. `draft` is what would be sent, or null when there is nothing to ask (a
 * document that no longer changes, or one missing who it is for); it is asked once it has rested, a later draft
 * replaces an answer still on its way, and an equal draft is not asked again. Null until the first answer, and
 * whenever the API refuses the draft: figures for something else are never shown as this one's.
 */
export function liveFigures<T>(
  draft: () => T | null,
  ask: (draft: T) => Promise<DocumentFigures | null>,
): Signal<DocumentFigures | null> {
  const delay = inject(PREVIEW_DELAY);
  const rested = computed(draft, { equal: (a, b) => JSON.stringify(a) === JSON.stringify(b) });
  return toSignal(
    toObservable(rested).pipe(
      debounceTime(delay),
      switchMap((body) => (body === null ? of(null) : from(ask(body)))),
      map((figures) => figures ?? null),
    ),
    { initialValue: null },
  );
}

/**
 * Each line's figures, found by its controls rather than by its place. The figures come by position, and stay until
 * the next answer: a line removed meanwhile moved the ones below it onto their neighbour's. They are placed once, when
 * they arrive; an answer about more lines than there are was asked before one was removed, and is left out, as is one
 * about another number of lines than those just drawn again from the saved document.
 */
export function figuresByLine<Line extends object>(
  figures: () => readonly (LineFigures | null)[] | null,
  lines: () => { readonly controls: readonly Line[] },
): (line: Line) => LineFigures | null {
  interface Source {
    readonly read: readonly (LineFigures | null)[] | null;
    readonly rows: { readonly controls: readonly Line[] };
  }
  const placed = linkedSignal<Source, ReadonlyMap<Line, LineFigures | null>>({
    source: () => ({ read: figures(), rows: lines() }),
    computation: ({ read, rows }, previous) => {
      const { controls } = rows;
      const missing = controls.length - (read?.length ?? 0);
      const fits = previous?.source.rows === rows ? missing >= 0 : missing === 0;
      return new Map(controls.map((line, index) => [line, fits ? (read?.[index] ?? null) : null]));
    },
  });
  return (line) => placed().get(line) ?? null;
}
