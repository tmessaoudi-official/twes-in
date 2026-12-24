// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, inject, Injectable } from '@angular/core';
import { saidAlready } from '../shared/errors/said-already';
import type { ReadFailure, UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';
import { keptAs } from '../shared/form/form-merge';
import { LatestRequest, requestState } from '../shared/feedback/request-state';
import { sessionSignal } from '../shared/session/session-data';
import { StepUp } from '../shared/step-up/step-up';
import { stepUpAsked } from '../shared/step-up/step-up-api';
import { TextCatalogueApi } from './text-catalogue-api';
import {
  type SavedText,
  type TextLevel,
  type TextPage,
  type TextQuery,
  type TextRefusalCode,
  TextRefused,
  type TextRow,
} from './texts-types';

/** A write's outcome: what was kept, why it was not, or nothing to say when an interceptor has said it already. */
export type TextOutcome<T> =
  | { readonly kept: true; readonly answer: T }
  | { readonly kept: false; readonly refusal: TextRefusalCode | UnknownRefusal | null };

/**
 * « Textes »: a page of the texts a level may word otherwise, read again as the words, the place or the language
 * change, and each text worded or taken back one at a time.
 */
@Injectable({ providedIn: 'root' })
export class TextsFacade {
  private readonly api = inject(TextCatalogueApi);
  private readonly stepUp = inject(StepUp);
  private readonly pageSignal = sessionSignal<TextPage>({ rows: [], total: 0 });
  private readonly state = requestState<ReadFailure>(failureOf);
  private readonly latest = new LatestRequest();

  readonly rows = computed(() => this.pageSignal().rows);
  readonly total = computed(() => this.pageSignal().total);
  readonly busy = this.state.busy;
  /** Whether the list could not be read: a refused save does not count, nor does it make the list unreadable. */
  readonly failed = this.state.readFailed;
  /** Why it could not be read, which the list names. */
  readonly failure = this.state.error;
  /** The filter the API refused the last read for, which the list names with « Effacer ce filtre »; false when none. */
  readonly readRefusedFilter = this.state.readRefusedFilter;

  async load(level: TextLevel, language: string, query: TextQuery): Promise<void> {
    await this.state.read(
      () =>
        this.latest.take(
          () => this.api.page(level, language, query),
          (page) => this.pageSignal.set(page),
        ),
      { failed: () => this.pageSignal.set({ rows: [], total: 0 }) },
    );
  }

  write(
    level: TextLevel,
    language: string,
    text: Pick<TextRow, 'domain' | 'key'>,
    value: string,
    version: number,
  ): Promise<TextOutcome<SavedText>> {
    return this.outcome(level, () => this.api.write(level, language, text, value, version)).then(
      async (outcome) =>
        !outcome.kept && outcome.refusal === 'changed'
          ? await this.heldAsSent(level, language, text, value, outcome)
          : outcome,
    );
  }

  /**
   * Sent again after its answer was lost, a wording met the version its own first send moved on: the level holding the
   * words sent, it is this write, kept at the version held now; otherwise another person's wording, refused as before.
   */
  private async heldAsSent(
    level: TextLevel,
    language: string,
    text: Pick<TextRow, 'domain' | 'key'>,
    value: string,
    refused: TextOutcome<SavedText>,
  ): Promise<TextOutcome<SavedText>> {
    let rows: readonly TextRow[];
    try {
      // The catalogue's words match a text's key; the page's largest size finds it among the others sharing them.
      rows = (
        await this.api.page(level, language, {
          words: text.key,
          place: null,
          changed: false,
          forms: false,
          page: 1,
          itemsPerPage: 200,
        })
      ).rows;
    } catch {
      // failure-kept: the refusal the write met is handed back, and said.
      return refused;
    }
    const row = rows.find((one) => one.domain === text.domain && one.key === text.key);
    const own =
      row === undefined ? null : level.kind === 'installation' ? row.installation : row.company;
    return row !== undefined && own !== null && keptAs(value, own)
      ? { kept: true, answer: { value: own, version: row.version } }
      : refused;
  }

  reset(
    level: TextLevel,
    language: string,
    text: Pick<TextRow, 'domain' | 'key'>,
    version: number,
  ): Promise<TextOutcome<null>> {
    return this.outcome(level, async () => {
      await this.api.reset(level, language, text, version);
      return null;
    });
  }

  /**
   * Runs a write marked busy; the installation's waits for the operator to prove who is at the screen again, as every
   * platform write does (docs/SPEC.md § 7, the step-up list).
   */
  private async outcome<T>(level: TextLevel, call: () => Promise<T>): Promise<TextOutcome<T>> {
    try {
      const answer = await this.state.marked(() =>
        level.kind === 'installation'
          ? this.stepUp.retrying(call, stepUpAsked, 'step_up.intro_change')
          : call(),
      );
      return { kept: true, answer };
    } catch (error) {
      if (saidAlready(error)) return { kept: false, refusal: null };
      if (error instanceof TextRefused) return { kept: false, refusal: error.code };
      // Only the connection is « try again in a moment »; an answer the API gave is named by its code.
      const failure = failureOf(error);
      return { kept: false, refusal: failure === 'network' ? 'unavailable' : failure };
    }
  }
}
