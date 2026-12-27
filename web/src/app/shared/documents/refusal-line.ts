// SPDX-License-Identifier: AGPL-3.0-or-later

import { type Signal, signal } from '@angular/core';
import type { TranslateService } from '@ngx-translate/core';
import type { FormAnswer } from '../feedback/request-state';
import type { FieldRefusal } from '../form/field-refusals';
import type { FieldError } from '../form/form-builder';
import type { RefusalFigures } from '../form/refusal-figures';
import { refusedError } from '../form/refusal-words';
import { refusalKey, type UnknownRefusal } from '../errors/unknown-refusal';

/**
 * The line a document's page says above its form when a step is refused. A refusal said under its field is not said
 * again there; one that no field shown takes (the document's lines as a whole, a field the form does not show) is said
 * in its own words rather than a list of everything that might be wrong. A conflict carrying its reason (a move the
 * document's state refuses, such as cancelling an invoiced note) is read as a refused value is, since the API answers
 * both alike; a code with no refusals behind it (a record changed meanwhile, a refusal without reasons) keeps the
 * code's words. What the page placed holds for the refusals it placed only, so a later step's refusals are read afresh.
 */
export class RefusalLine {
  private readonly placedOf = signal<{
    of: readonly FieldRefusal[];
    unplaced: readonly FieldRefusal[];
  } | null>(null);

  constructor(
    private readonly refusals: Signal<readonly FieldRefusal[]>,
    private readonly prefix: string,
    private readonly translate: TranslateService,
    private readonly figures: RefusalFigures,
  ) {}

  /** The page said `of` under its fields but for `unplaced`. */
  placed(of: readonly FieldRefusal[], unplaced: readonly FieldRefusal[]): void {
    this.placedOf.set({ of, unplaced });
  }

  /**
   * What the line says for the page's error code, null when the fields already say it all; an answer the page has no
   * words for is said in the one sentence naming its code, whatever the fields hold.
   */
  for(code: string | UnknownRefusal): FieldError | null {
    if (typeof code !== 'string') return refusalKey(this.prefix, code);
    const refusals = this.refusals();
    if ((code !== 'invalid' && code !== 'conflict') || refusals.length === 0)
      return { key: this.prefix + code, params: {} };
    const placed = this.placedOf();
    const unplaced = placed !== null && placed.of === refusals ? placed.unplaced : refusals;
    const [first] = unplaced;
    return first === undefined
      ? null
      : refusedError(this.translate, first, first.params, this.figures);
  }
}

/**
 * The refusal saying a document has moved on from the state its screen stood on: a conflict refused as a whole, such
 * as a revision or an issue refused once it is issued, sent or recorded, often by this person's own step whose answer
 * was lost. The page reads the record again and says it (`LiveRecord.movedOn`); a conflict on a field stays under it.
 */
export function movedOnRefusal(
  code: string | UnknownRefusal | null,
  refusals: readonly FieldRefusal[],
): FieldRefusal | null {
  return code === 'conflict' ? (refusals.find((each) => each.field === '') ?? null) : null;
}

/**
 * Whether a dialog's step was refused as a whole rather than on one of its fields: the state the page behind it stood
 * on is likely gone (delivered, answered already), so the page reads the record again once the dialog, which said why,
 * is left (`LiveRecord.savedBeside`).
 */
export function refusedAsWhole(answer: FormAnswer<unknown>): boolean {
  return answer !== null && 'refused' in answer && answer.refused.some((each) => each.field === '');
}
