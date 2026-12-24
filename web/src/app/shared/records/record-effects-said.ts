// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import type { SaidEffect } from '../effects/effects';
import { Feedback } from '../feedback/feedback';
import { TextsParts } from '../i18n/texts-part';
import {
  FOLLOWED_MERGE,
  IMPORT_CHANGES_KEPT,
  IMPORT_CHANGES_NOTED,
  LINKS_CLEARED,
  LINKS_NOT_RESTORED,
  MERGE_VALUES_KEPT,
  PLACED_NOT_RESTORED,
} from './record-effects';
import type { TableCount } from './record-removals-api';
import { placedCounts, tableCounts } from './record-tables';
import { RECORDS_TEXTS } from './records-texts';

/**
 * Says the links a delete emptied, and those its restore left, once the delete's own toast has closed (docs/SPEC.md
 * § 7: never silent), the values a merge's undo left on the record kept, what came back under the record a merge
 * kept since, and an import's changes its restore left: one sentence per kind, each table counted in words. Past what a
 * header carries the API folds a kind to its count, said as other records.
 */
@Injectable({ providedIn: 'root' })
export class RecordEffectsSaid {
  private readonly feedback = inject(Feedback);
  private readonly texts = inject(TextsParts);
  private readonly translate = inject(TranslateService);

  async said(effects: readonly SaidEffect[]): Promise<void> {
    await this.texts.open(RECORDS_TEXTS);
    for (const kind of [
      LINKS_CLEARED,
      LINKS_NOT_RESTORED,
      PLACED_NOT_RESTORED,
      MERGE_VALUES_KEPT,
      FOLLOWED_MERGE,
    ]) {
      const own = effects.filter((effect) => effect.kind === kind);
      if (own.length === 0) continue;
      await this.feedback.idle();
      const uses = own.map(countOf);
      this.feedback.notice(kind, {
        links: this.counted(kind === PLACED_NOT_RESTORED ? placedCounts(uses) : tableCounts(uses)),
      });
    }
    const kept = effects.filter((effect) => effect.kind === IMPORT_CHANGES_KEPT);
    if (kept.length > 0) {
      await this.feedback.idle();
      this.feedback.notice(IMPORT_CHANGES_KEPT, {
        count: kept.reduce((sum, effect) => sum + changesOf(effect), 0),
      });
    }
    const noted = effects.filter((effect) => effect.kind === IMPORT_CHANGES_NOTED);
    if (noted.length > 0) {
      await this.feedback.idle();
      const count = noted.reduce((sum, effect) => sum + changesOf(effect), 0);
      const names = noted.map((effect) => effect.params['names']);
      // A folded answer names nothing: the records are counted alone, never half named.
      if (names.every((name) => typeof name === 'string')) {
        this.feedback.notice(IMPORT_CHANGES_NOTED, { count, names: names.join(', ') });
      } else {
        this.feedback.notice(`${IMPORT_CHANGES_NOTED}_counted`, { count });
      }
    }
  }

  /** « 2 sous-catégories et 1 fournisseur », a table the screens do not name counted as other records. */
  private counted(counts: readonly { readonly key: string; readonly count: number }[]): string {
    const language =
      this.translate.getCurrentLang() ?? this.translate.getFallbackLang() ?? undefined;
    return new Intl.ListFormat(language, { type: 'conjunction' }).format(
      counts.map(({ key, count }) => this.translate.instant(key, { count }) as string),
    );
  }
}

/** An import restore's changes left, or a folded answer's count of them. */
function changesOf(effect: SaidEffect): number {
  const { count } = effect.params;
  return typeof count === 'number' ? count : (effect.count ?? 1);
}

function countOf(effect: SaidEffect): TableCount {
  const { table, count } = effect.params;
  return typeof table === 'string' && typeof count === 'number'
    ? { table, count }
    : { table: 'other', count: effect.count ?? 1 };
}
