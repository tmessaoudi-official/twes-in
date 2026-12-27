// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { refusedFor } from '../shared/errors/said-already';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf, isUnreachable, unknownRefusal } from '../shared/errors/unknown-refusal-api';
import { refusalsIn } from '../shared/form/field-refusals';

/** The parts « Effacer des données » offers today, in the page's order. */
export const ERASURE_PARTS = [
  'stock_map',
  'drafts',
  'products',
  'customers',
  'vendors',
  'stock_reset',
] as const;
export type ErasurePart = (typeof ERASURE_PARTS)[number];

/** What a part would take now, by the word the page counts it under (« floors », « archived »). */
export interface PartCounts {
  readonly part: ErasurePart;
  readonly counts: Readonly<Record<string, number>>;
}

export interface Erasure {
  readonly id: string;
  readonly parts: readonly ErasurePart[];
  readonly counts: Readonly<Record<string, Readonly<Record<string, number>>>>;
  /** ISO moments. */
  readonly erasedAt: string;
  readonly effectiveAt: string;
  readonly state: 'pending' | 'undone' | 'final';
  /** The kinds of change said once it went or came back, on which open screens read again. */
  readonly kinds: readonly string[];
}

export interface ErasurePreview {
  readonly parts: readonly PartCounts[];
  readonly pending: Erasure | null;
}

/** Why the API refused, as the page and the banner translate it. */
export type ErasureError =
  | 'network'
  | 'not_found'
  | 'owner_only'
  | 'step_up_required'
  | 'erasure_pending'
  | 'erasure_final'
  | 'erasure_undone'
  | 'erasure_conflict'
  | 'erasure_names_deleted'
  | 'erasure_stock_counted_since'
  | 'erasure_stock_product_merged'
  | 'erasure_stock_serial_back'
  | 'erasure_stock_period_closed'
  | 'no_part'
  | 'unknown_part';

/**
 * Thrown when the API refuses; carries the code, and the table to look in: for a conflict the one something new stands
 * in, for a record deleted since the one it was in. `named` is what the sentence of a stock left at zero names: the
 * product, the place, the serial number.
 */
export class ErasureRefused extends Error {
  constructor(
    readonly code: ErasureError | UnknownRefusal,
    readonly table: string | null = null,
    readonly named: Readonly<Record<string, string>> = {},
  ) {
    super(codeText(code));
  }
}

/**
 * The HTTP edge of « Effacer des données ». Its endpoints are plain controllers, outside the OpenAPI document, so the
 * shapes are declared here.
 */
@Injectable({ providedIn: 'root' })
export class DataErasureApi {
  private readonly http = inject(HttpClient);

  /**
   * What would go, counted now; only within minutes of proving who is at the screen. Each part as it would go alone, or
   * the parts named as they would go together: a customer only a draft names is erased with the drafts, and switched off
   * without them.
   */
  async preview(companyId: string, together: readonly ErasurePart[] = []): Promise<ErasurePreview> {
    let params = new HttpParams();
    for (const part of together) params = params.append('parts[]', part);
    return this.call(() =>
      this.http.get<ErasurePreview>(`${base(companyId)}/data-erasure`, { params }),
    );
  }

  async erase(companyId: string, parts: readonly ErasurePart[]): Promise<Erasure> {
    return this.call(() => this.http.post<Erasure>(`${base(companyId)}/data-erasures`, { parts }));
  }

  /** The erasure that may still be undone, or null. */
  async pending(companyId: string): Promise<Erasure | null> {
    return this.call(() =>
      this.http.get<Erasure | null>(`${base(companyId)}/data-erasures/pending`),
    );
  }

  async undo(companyId: string, erasureId: string): Promise<Erasure> {
    return this.call(() =>
      this.http.post<Erasure>(
        `${base(companyId)}/data-erasures/${encodeURIComponent(erasureId)}/undo`,
        null,
      ),
    );
  }

  private async call<T>(request: () => ReturnType<HttpClient['get']>): Promise<T> {
    try {
      return (await firstValueFrom(request())) as T;
    } catch (error) {
      throw refusal(error);
    }
  }
}

const base = (companyId: string): string => `/api/companies/${encodeURIComponent(companyId)}`;

const CODES: readonly ErasureError[] = [
  'owner_only',
  'step_up_required',
  'erasure_pending',
  'erasure_final',
  'erasure_undone',
  'erasure_conflict',
  'erasure_names_deleted',
  'erasure_stock_counted_since',
  'erasure_stock_product_merged',
  'erasure_stock_serial_back',
  'erasure_stock_period_closed',
  'no_part',
  'unknown_part',
];

function refusal(error: unknown): ErasureRefused {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return refusedFor(error, new ErasureRefused(failureOf(error)));
  }
  if (error.status === 404) return refusedFor(error, new ErasureRefused('not_found'));
  const body: unknown = error.error;
  // The act refused is an `{error}`; the parts chosen refused, a violation on `parts`.
  const code =
    (typeof body === 'object' && body !== null
      ? (body as Record<string, unknown>)['error']
      : null) ?? refusalsIn(body)[0]?.reason;
  const table =
    typeof body === 'object' && body !== null
      ? (body as Record<string, unknown>)[code === 'erasure_names_deleted' ? 'names' : 'table']
      : null;
  const known = CODES.find((candidate) => candidate === code);
  return refusedFor(
    error,
    new ErasureRefused(
      known ?? unknownRefusal(error),
      typeof table === 'string' ? table : null,
      known?.startsWith('erasure_stock_') === true ? namedIn(body) : {},
    ),
  );
}

/** What a stock's refusal names beside its code. */
function namedIn(body: unknown): Record<string, string> {
  const named: Record<string, string> = {};
  for (const [key, value] of Object.entries(body as Record<string, unknown>)) {
    if (key !== 'error' && typeof value === 'string') named[key] = value;
  }
  return named;
}
