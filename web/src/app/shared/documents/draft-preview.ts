// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, effect, signal, untracked } from '@angular/core';

/**
 * What numbering a draft would give it now (its number, and what else its preview says), for the question asked before
 * the draft is numbered. It is read when the draft is, and `readNow` reads it again as the question opens: another
 * document numbered meanwhile takes the number first, and says nothing to this page.
 */
export class DraftPreview<D, P> {
  /** What was answered, of the draft as it was read: it says nothing of the draft read since. */
  private readonly read = signal<{ readonly of: D; readonly preview: P | null } | null>(null);
  /** The read on its way, which a question opening meanwhile waits for rather than ask for another. */
  private reading: { readonly of: D; readonly done: Promise<void> } | null = null;

  /** Null until it is known, when it could not be read, and while there is no draft to number. */
  readonly value = computed<P | null>(() => {
    const read = this.read();
    return read !== null && read.of === this.draft() ? read.preview : null;
  });

  /** `draft` is the saved draft whoever is here may number, or null; made where effects can be. */
  constructor(
    private readonly draft: () => D | null,
    private readonly ask: (draft: D) => Promise<P | null>,
  ) {
    effect(() => {
      if (this.draft() !== null) untracked(() => void this.readNow());
    });
  }

  async readNow(): Promise<void> {
    const of = this.draft();
    if (of === null) return;
    if (this.reading?.of !== of) {
      const reading = {
        of,
        done: this.ask(of).then((preview) => {
          if (this.reading === reading) this.reading = null;
          if (this.draft() === of) this.read.set({ of, preview });
        }),
      };
      this.reading = reading;
    }
    await this.reading.done;
  }
}
