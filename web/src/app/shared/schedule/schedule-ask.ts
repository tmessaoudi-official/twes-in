// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, signal } from '@angular/core';
import { TranslateService } from '@ngx-translate/core';
import { saidAlready } from '../errors/said-already';
import type { UnknownRefusal } from '../errors/unknown-refusal';
import type { Feedback } from '../feedback/feedback';
import type { FormAnswer } from '../feedback/request-state';
import type { FieldRefusal } from '../form/field-refusals';
import type { DescriptorFormGroup, FieldError } from '../form/form-builder';
import type { FieldConflict } from '../form/form-merge';
import { FormStep } from '../form/form-step';
import type { FormValues } from '../form/form-types';
import { RefusalFigures } from '../form/refusal-figures';

/**
 * What the page answers a schedule sent from its dialog: kept (or nothing left to ask, the record being gone), which
 * closes it; the fields refused, said under them; a version saved since, the form holding theirs where nothing was
 * typed and the fields both changed offered both ways; null for any other failure, which the page has said, the
 * dialog keeping what was typed for it to be sent again.
 */
export type ScheduleAnswer = FormAnswer<null> | { readonly conflicts: readonly FieldConflict[] };

/** One send at a time of a schedule asked in a dialog, which closes only on what was kept. */
export class ScheduleAsk {
  private readonly step = new FormStep(inject(TranslateService), inject(RefusalFigures));
  readonly busy = this.step.busy;
  readonly unplaced = this.step.unplaced;
  readonly conflicts = signal<readonly FieldConflict[]>([]);

  constructor(private readonly group: DescriptorFormGroup) {}

  /** Theirs replaces what is typed; mine keeps it. Either way the field is no longer in question. */
  resolve({ field, choice }: { field: string; choice: 'theirs' | 'mine' }): void {
    const conflict = this.conflicts().find((one) => one.field === field);
    if (conflict === undefined) return;
    if (choice === 'theirs') this.group.controls[field]?.setValue(conflict.theirs);
    this.conflicts.update((all) => all.filter((one) => one !== conflict));
  }

  /**
   * Sends what the form holds; true once there is nothing left to ask. `wrong` shows what cannot be sent, `place` says
   * the refusals under the fields it can and hands back the rest, said on the dialog's own line.
   */
  async send(
    send: (values: FormValues) => Promise<ScheduleAnswer>,
    wrong: () => void,
    place: (refusals: readonly FieldRefusal[]) => readonly FieldRefusal[],
  ): Promise<boolean> {
    if (this.busy()) return false;
    if (this.group.invalid) {
      wrong();
      return false;
    }
    const answer = await this.step.run<null>(async () => {
      const answered = await send(this.group.getRawValue() as FormValues);
      if (answered === null || !('conflicts' in answered)) return answered;
      this.conflicts.set(answered.conflicts);
      return null;
    }, place);
    return answer !== null && answer !== 'refused';
  }
}

/** A feature's refusal of a schedule: its code, and the fields it names. */
interface ScheduleRefusal {
  readonly code: string | UnknownRefusal;
  readonly refusals: readonly FieldRefusal[];
}

/**
 * What a schedule not kept answers its dialog: the fields refused, for it to say; else null, the failure said here in
 * `words`, unless an interceptor has said it. A record that is gone leaves nothing to ask.
 */
export function scheduleNotKept(
  error: unknown,
  words: (error: unknown) => FieldError,
  feedback: Feedback,
): ScheduleAnswer {
  const { code, refusals = [] } = (error ?? {}) as Partial<ScheduleRefusal>;
  if (refusals.length > 0) return { refused: refusals };
  if (!saidAlready(error)) {
    const said = words(error);
    feedback.failure(said.key, said.params);
  }
  return code === 'not_found' ? { kept: null } : null;
}
