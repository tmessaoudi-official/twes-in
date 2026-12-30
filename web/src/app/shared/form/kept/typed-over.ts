// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, effect, inject, linkedSignal, type Signal, untracked } from '@angular/core';
import { Feedback } from '../../feedback/feedback';

type Values<T> = Readonly<Record<string, T>>;

/** Values shown for editing one by one outside a form: what the API holds, and over it what a person typed. */
export interface TypedOver<T> {
  /** What is typed and not saved, by key; a key never typed in is absent. */
  readonly typed: Signal<Values<T>>;
  type(key: string, value: T): void;
  /** Runs the save of these values: a key typed in again before it answers keeps that typing over what was saved. */
  saving<R>(values: Values<T>, save: () => Promise<R>): Promise<R>;
}

/**
 * Keeps what is typed through every reading of what is held, for each key whose held value did not move. One somebody
 * else moved shows what is held now, and the screen says so: what was typed answered a value that is no longer there.
 * `replacedSays` is that sentence. Call it in the page's injection context.
 */
export function typedOver<T>(held: () => Values<T> | null, replacedSays: string): TypedOver<T> {
  const feedback = inject(Feedback);
  let sent: Values<T> = {};
  const state = linkedSignal<Values<T>, { typed: Values<T>; replaced: boolean }>({
    source: computed(() => held() ?? {}),
    computation: (now, previous) => {
      if (previous === undefined) return { typed: {}, replaced: false };
      const typed: Record<string, T> = {};
      let replaced = false;
      for (const [key, value] of Object.entries(previous.value.typed)) {
        if (Object.is(now[key], previous.source[key])) typed[key] = value;
        else if (key in sent) {
          if (!Object.is(value, sent[key])) typed[key] = value;
        } else if (!Object.is(value, previous.source[key]) && !Object.is(value, now[key])) {
          // Put back as it was held, or the very value now held, nothing typed is lost: only the rest is said.
          replaced = true;
        }
      }
      return { typed, replaced };
    },
  });
  const typed = computed(() => state().typed);
  effect(() => {
    if (state().replaced) untracked(() => feedback.notice(replacedSays));
  });
  return {
    typed,
    type: (key, value) =>
      state.update((now) => ({ typed: { ...now.typed, [key]: value }, replaced: false })),
    saving: async (values, save) => {
      sent = values;
      try {
        return await save();
      } finally {
        // Read while what was sent is known: what the save brought is told apart from another person's.
        untracked(typed);
        sent = {};
      }
    },
  };
}
