// SPDX-License-Identifier: AGPL-3.0-or-later

import { LatestRequest } from '../shared/feedback/request-state';
import { OpenSubject } from '../shared/feedback/open-subject';
import { inject, Injectable, Injector } from '@angular/core';
import { sessionLeft } from '../shared/errors/said-already';
import type { ReadFailure } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { FORM_REFUSAL_TEXTS } from '../shared/form/form-refusal-texts';
import { TextsParts } from '../shared/i18n/texts-part';
import type { ExportFormat } from '../shared/list/export-address';
import { ReportsApi } from './reports-api';
import {
  ReportGone,
  ReportRefused,
  type ReportDocuments,
  type ReportEntry,
  type ReportQuery,
  type ReportResult,
} from './reports-types';
import { sessionSignal } from '../shared/session/session-data';

/**
 * A report being read. `gone` is a report nobody here may read, of a module switched off, or that does not exist;
 * `refused` a question the API cannot answer, such as a period longer than the operator allows, with the reason it
 * gave, which tells what to change; `unavailable` a report that could not be read, through the connection or by an
 * answer the page has no words for, which it then names by its code rather than as the connection.
 */
export type ReportState =
  | { readonly status: 'loading' }
  | { readonly status: 'ready'; readonly result: ReportResult }
  | { readonly status: 'gone' }
  | { readonly status: 'refused'; readonly refusal: FieldRefusal | null }
  | { readonly status: 'unavailable'; readonly failure: ReadFailure };

/** The reports as signals: the catalogue the area offers, and the report on screen. */
@Injectable({ providedIn: 'root' })
export class ReportsFacade {
  private readonly api = inject(ReportsApi);
  private readonly injector = inject(Injector);
  private readonly catalogueSignal = sessionSignal<readonly ReportEntry[] | null>(null);
  private readonly catalogueFailedSignal = sessionSignal<ReadFailure | null>(null);
  private readonly reportSignal = sessionSignal<ReportState>({ status: 'loading' });
  private readonly catalogues = new LatestRequest();
  /** The report on screen: a new question keeps its figures until answered, another report empties them. */
  private readonly shown = new OpenSubject(() => this.reportSignal.set({ status: 'loading' }));

  readonly catalogue = this.catalogueSignal.asReadonly();
  readonly catalogueFailed = this.catalogueFailedSignal.asReadonly();
  readonly report = this.reportSignal.asReadonly();

  /** Reads the catalogue again; what was shown stays until the answer replaces it. */
  async loadCatalogue(companyId: string): Promise<void> {
    try {
      await this.catalogues.take(
        () => this.api.catalogue(companyId),
        (catalogue) => {
          this.catalogueSignal.set(catalogue);
          this.catalogueFailedSignal.set(null);
        },
      );
    } catch (error) {
      // An answer for a session that moved is not this one's: what is shown stays, and nothing is said.
      // answer-order: `take` lets only the latest question's failure through.
      if (!sessionLeft(error)) this.catalogueFailedSignal.set(failureOf(error));
    }
  }

  /** Reads a report as asked; the report shown stays until the answer replaces it, so a reload does not flicker. */
  async loadReport(companyId: string, key: string, query: ReportQuery): Promise<void> {
    try {
      await this.shown.open(
        key,
        () => this.answered(companyId, key, query),
        (state) => this.reportSignal.set(state),
      );
    } catch (error) {
      // An answer for a session that moved is not this one's: what is shown stays.
      if (!sessionLeft(error)) throw error;
    }
  }

  /** What the report asked for comes to: its figures, or why it has none. */
  private async answered(companyId: string, key: string, query: ReportQuery): Promise<ReportState> {
    try {
      return { status: 'ready', result: await this.api.report(companyId, key, query) };
    } catch (error) {
      if (sessionLeft(error)) throw error;
      if (error instanceof ReportGone) return { status: 'gone' };
      return error instanceof ReportRefused
        ? { status: 'refused', refusal: await this.worded(error) }
        : { status: 'unavailable', failure: failureOf(error) };
    }
  }

  /** The reason the API worded, its texts opened first; were they not to come, the page's own sentence stands. */
  private async worded(refused: ReportRefused): Promise<FieldRefusal | null> {
    const refusal = refused.refusals.find((one) => one.reason !== null) ?? null;
    if (refusal !== null)
      await this.injector
        .get(TextsParts)
        .open(FORM_REFUSAL_TEXTS)
        .catch(() => {
          // failure-kept: a read of words: unread, a refusal says « Valeur refusée. », as every form does for one it has no words for.
        });
    return refusal;
  }

  /** Forgets the report shown, so another report never opens on the last one's figures. */
  forgetReport(): void {
    this.shown.close();
  }

  documents(
    companyId: string,
    key: string,
    query: ReportQuery,
    row: string,
  ): Promise<ReportDocuments> {
    return this.api.documents(companyId, key, query, row);
  }

  exportAddress(companyId: string, key: string, query: ReportQuery, format: ExportFormat): string {
    return this.api.exportAddress(companyId, key, query, format);
  }
}
