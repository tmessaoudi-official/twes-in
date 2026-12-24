// SPDX-License-Identifier: AGPL-3.0-or-later

import { LatestRequest } from '../shared/feedback/request-state';
import { DestroyRef, DOCUMENT, inject, Injectable, signal } from '@angular/core';
import { sessionLeft } from '../shared/errors/said-already';
import { WatchApi } from './watch-api';
import {
  WatchSubjectGone,
  type WatchError,
  type WatchRowPage,
  type WatchSummary,
} from './watch-types';
import { SessionData, sessionSignal } from '../shared/session/session-data';
import { failureOf } from '../shared/errors/unknown-refusal-api';
import type { ReadFailure } from '../shared/errors/unknown-refusal';

/** The longest a summary waits to be read again: a moment past it is read again then, and its answer says the next. */
const AT_MOST = 24 * 60 * 60 * 1000;
/** How long after a summary that could not be read it is asked again: no change may come to a quiet screen to ask it. */
const RETRY_AFTER = 60 * 1000;

/** The page of a subject being read; `gone` is a subject switched off, unknown, or not for this reader. */
export type WatchRowsState =
  | { readonly status: 'loading' }
  | { readonly status: 'ready'; readonly page: WatchRowPage }
  | { readonly status: 'gone' }
  | { readonly status: 'unavailable'; readonly failure: ReadFailure };

/** « À surveiller » as signals: the home's count, the overview and a subject's page read the same summary. */
@Injectable({ providedIn: 'root' })
export class WatchFacade {
  private readonly api = inject(WatchApi);
  private readonly summarySignal = sessionSignal<WatchSummary | null>(null);
  private readonly errorSignal = sessionSignal<WatchError | null>(null);
  private readonly rowsSignal = sessionSignal<WatchRowsState>({ status: 'loading' });
  // session-kept: a count of readings, which names nobody and nothing of a company.
  private readonly renewedSignal = signal(0);
  private readonly pages = new LatestRequest();
  /** The subject whose rows are held: another's are never drawn in its table. */
  private kind: string | null = null;

  readonly summary = this.summarySignal.asReadonly();
  readonly error = this.errorSignal.asReadonly();
  readonly rows = this.rowsSignal.asReadonly();
  /** Moved on by each summary time alone brought, no change having been said: a page of rows reads itself again on it. */
  readonly renewed = this.renewedSignal.asReadonly();

  private readonly document = inject(DOCUMENT);
  private timer: ReturnType<typeof setTimeout> | null = null;
  private due: { readonly companyId: string; readonly at: number } | null = null;
  /** Moved on by each reading, and each time the session leaves its company: an answer asked before is dropped. */
  private readonly summaries = new LatestRequest();

  constructor() {
    const destroyRef = inject(DestroyRef);
    inject(SessionData).keep(
      () => {
        this.summaries.next();
        this.disarm();
      },
      'company',
      destroyRef,
    );
    // A hidden tab's timers are slowed or held by the browser: shown again past the moment, it reads at once.
    const shown = () => {
      const due = this.due;
      if (this.document.visibilityState !== 'hidden' && due !== null && Date.now() >= due.at)
        void this.renew(due.companyId);
    };
    this.document.addEventListener('visibilitychange', shown);
    destroyRef.onDestroy(() => {
      this.document.removeEventListener('visibilitychange', shown);
      this.disarm();
    });
  }

  /**
   * Reads the summary again; what was shown stays until the answer replaces it, so a reload does not flicker. Each
   * answer sets the one timer for when it says to read again, whoever asked.
   */
  async load(companyId: string): Promise<void> {
    try {
      // Neither shown nor read again once the session has left that company: it would renew itself on a quiet screen.
      await this.summaries.take(
        () => this.api.summary(companyId),
        (summary) => {
          this.summarySignal.set(summary);
          this.errorSignal.set(null);
          this.arm(companyId, summary.readAgainIn * 1000);
        },
      );
      // session-left: the reading SessionData's forget moves on drops a late answer, a refusal included.
    } catch (error) {
      // answer-order: `take` lets only the latest question's failure through.
      this.errorSignal.set(failureOf(error));
      this.arm(companyId, RETRY_AFTER);
    }
  }

  /** The summary read because its moment came; the rows on screen, which nothing says changed, are then read too. */
  private async renew(companyId: string): Promise<void> {
    await this.load(companyId);
    // answer-order: a count of readings, which no answer sets.
    this.renewedSignal.update((times) => times + 1);
  }

  /**
   * A subject opened: rows of another one read as loading, and so do those of the same one that could not be read
   * before, since the table that asks for them is drawn again.
   */
  enter(kind: string): void {
    const status = this.rowsSignal().status;
    if (this.kind === kind && status !== 'gone' && status !== 'unavailable') return;
    this.pages.next();
    this.kind = kind;
    this.rowsSignal.set({ status: 'loading' });
  }

  /** Reads one page of a subject; the page shown stays until the answer replaces it, unless it is another subject's. */
  async loadRows(
    companyId: string,
    kind: string,
    pageIndex: number,
    pageSize: number,
  ): Promise<void> {
    if (this.kind !== kind) this.enter(kind);
    try {
      await this.pages.take(
        () => this.api.rows(companyId, kind, pageIndex, pageSize),
        (page) => this.rowsSignal.set({ status: 'ready', page }),
      );
    } catch (error) {
      // An answer for a session that moved is not this one's: what is shown stays.
      if (sessionLeft(error)) return;
      // 404 is the API's one answer for a subject unknown, switched off or not for this role; one with nothing left to
      // act on answers an empty page.
      // answer-order: `take` lets only the latest question's failure through.
      this.rowsSignal.set(
        error instanceof WatchSubjectGone
          ? { status: 'gone' }
          : { status: 'unavailable', failure: failureOf(error) },
      );
    }
  }

  /** The moment is this browser's own, counted from the answer, so a clock set otherwise than the server's moves nothing. */
  private arm(companyId: string, inMs: number): void {
    this.disarm();
    this.due = { companyId, at: Date.now() + inMs };
    this.timer = setTimeout(() => void this.renew(companyId), Math.min(inMs, AT_MOST));
  }

  private disarm(): void {
    if (this.timer !== null) clearTimeout(this.timer);
    this.timer = null;
    this.due = null;
  }
}
