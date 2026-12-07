// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { refusedFor } from '../errors/said-already';
import { codeText, type UnknownRefusal } from '../errors/unknown-refusal';
import { failureOf, isUnreachable, unknownRefusal } from '../errors/unknown-refusal-api';

/** One record a delete took, named as it read when it went: the only thing « Récemment supprimés » shows of it. */
export interface RemovedItem {
  readonly id: string;
  readonly label: string;
}

/**
 * Records of one subject deleted, or merged into another, at once, restorable together until `effectiveAt`: a merge's
 * undo also points back at them whatever it moved.
 */
export type RecordRemoval = RemovalCommon &
  (
    | { readonly kind: 'delete'; readonly kept: null }
    /** `kept` is the record the others were merged into. */
    | { readonly kind: 'merge'; readonly kept: RemovedItem }
    /** What « Annuler cet import » took: putting it back stands the import again, its stock with it. */
    | { readonly kind: 'import'; readonly kept: null }
  );

interface RemovalCommon {
  readonly id: string;
  /** The subject's table, `vendor` first. */
  readonly subject: string;
  readonly items: readonly RemovedItem[];
  /** ISO moments. */
  readonly removedAt: string;
  readonly effectiveAt: string;
  readonly state: 'pending' | 'restored' | 'final';
}

/** What still names a record, by the table and column that names it. */
export interface RecordUse {
  readonly table: string;
  readonly column: string;
  readonly count: number;
}

export interface RecordInUse {
  readonly id: string;
  readonly label: string;
  readonly uses: readonly RecordUse[];
}

/** Rows of one table, counted. */
export interface TableCount {
  readonly table: string;
  readonly count: number;
}

/**
 * What a merge would do to one record, said before it runs: what names it and moves to the record kept, what names it
 * and stays, as the books and the stock recorded it, and what its module carries beyond the rows. Counts only.
 */
export interface MergePreview extends RemovedItem {
  readonly moves: readonly TableCount[];
  readonly stays: readonly TableCount[];
  readonly carries: readonly MergeCarry[];
}

/**
 * What a merge carries of one record beyond its rows, as the subject's module says it before the merge runs: a kind the
 * screen words and its figures, only those the reader may read (a product's goods, their places and their worth).
 */
export interface MergeCarry {
  readonly kind: string;
  readonly params: Readonly<Record<string, string | number>>;
}

/** Why the API refused, as the screens translate it. */
export type RemovalError =
  | 'network'
  | 'not_found'
  | 'no_record'
  | 'record_used'
  | 'restore_conflict'
  | 'removal_final'
  | 'removal_restored'
  | 'merge_undone'
  | 'merge_into_itself'
  | 'merge_cycle'
  | 'merge_conflict'
  | 'merge_alias'
  | 'merge_mismatch'
  | 'merge_transacted'
  | 'merge_refused'
  | 'step_up_required';

/**
 * Thrown when the API refuses. A record in use carries what names each record; a mismatch, the column the records
 * disagree on; an undo refused, what names the record kept since the merge; a merge a module refused, its reason and
 * the words it named (a reference, a serial number).
 */
export class RemovalRefused extends Error {
  constructor(
    readonly code: RemovalError | UnknownRefusal,
    readonly records: readonly RecordInUse[] = [],
    readonly column: string | null = null,
    readonly uses: readonly TableCount[] = [],
    readonly reason: string | null = null,
    readonly params: Readonly<Record<string, string>> = {},
  ) {
    super(codeText(code));
  }
}

/**
 * The HTTP edge of deleting records and « Récemment supprimés », shared by every subject that can be deleted. Its
 * endpoints are plain controllers, outside the OpenAPI document, so the shapes are declared here.
 */
@Injectable({ providedIn: 'root' })
export class RecordRemovalsApi {
  private readonly http = inject(HttpClient);

  /** Deletes the records, all of them or none. */
  async remove(companyId: string, subject: string, ids: readonly string[]): Promise<RecordRemoval> {
    return this.call(() =>
      this.http.post<RecordRemoval>(`${base(companyId)}/record-removals`, { subject, ids }),
    );
  }

  /**
   * Merges the records into the one kept, all of them or none. The API holds it back as `step_up_required` until the
   * person proved who they are in the last few minutes.
   */
  async merge(
    companyId: string,
    subject: string,
    keptId: string,
    ids: readonly string[],
  ): Promise<RecordRemoval> {
    return this.call(() =>
      this.http.post<RecordRemoval>(`${base(companyId)}/record-merges`, { subject, keptId, ids }),
    );
  }

  /** What merging these records would move and leave, record by record, asked before the person picks the one kept. */
  async previewMerge(
    companyId: string,
    subject: string,
    ids: readonly string[],
  ): Promise<MergePreview[]> {
    let params = new HttpParams().set('subject', subject);
    for (const id of ids) params = params.append('ids[]', id);
    return this.call(() =>
      this.http.get<MergePreview[]>(`${base(companyId)}/record-merges/preview`, { params }),
    );
  }

  /** The deletes still restorable, of the subjects the person may write, the newest first. */
  async pending(companyId: string): Promise<RecordRemoval[]> {
    return this.call(() => this.http.get<RecordRemoval[]>(`${base(companyId)}/record-removals`));
  }

  /** Puts a delete back, or undoes a merge, which also takes a recent proof. */
  async restore(companyId: string, removalId: string): Promise<RecordRemoval> {
    return this.call(() =>
      this.http.post<RecordRemoval>(
        // restore-refusals: a whole record put back from the bin, whose refusals are the bin's own codes, not a file's.
        `${base(companyId)}/record-removals/${encodeURIComponent(removalId)}/restore`,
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

const CODES: readonly RemovalError[] = [
  'no_record',
  'record_used',
  'restore_conflict',
  'removal_final',
  'removal_restored',
  'merge_undone',
  'merge_into_itself',
  'merge_cycle',
  'merge_conflict',
  'merge_alias',
  'merge_mismatch',
  'merge_transacted',
  'merge_refused',
  'step_up_required',
];

function refusal(error: unknown): RemovalRefused {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return refusedFor(error, new RemovalRefused(failureOf(error)));
  }
  if (error.status === 404) return refusedFor(error, new RemovalRefused('not_found'));
  const body: unknown = error.error;
  const fields = typeof body === 'object' && body !== null ? (body as Record<string, unknown>) : {};
  const known = CODES.find((candidate) => candidate === fields['error']);
  const records = Array.isArray(fields['records']) ? (fields['records'] as RecordInUse[]) : [];
  const column = typeof fields['column'] === 'string' ? fields['column'] : null;
  const uses = Array.isArray(fields['uses']) ? (fields['uses'] as TableCount[]) : [];
  const reason = typeof fields['reason'] === 'string' ? fields['reason'] : null;
  return refusedFor(
    error,
    new RemovalRefused(
      known ?? unknownRefusal(error),
      known === 'record_used' ? records : [],
      known === 'merge_mismatch' ? column : null,
      known === 'merge_transacted' ? uses : [],
      known === 'merge_refused' ? reason : null,
      known === 'merge_refused' ? namedWords(fields) : {},
    ),
  );
}

/** What a module's refusal named beside its reason, its words alone: a count or a list is no word a sentence takes. */
function namedWords(fields: Record<string, unknown>): Record<string, string> {
  return Object.fromEntries(
    Object.entries(fields).filter(
      (entry): entry is [string, string] =>
        entry[0] !== 'error' && entry[0] !== 'reason' && typeof entry[1] === 'string',
    ),
  );
}
