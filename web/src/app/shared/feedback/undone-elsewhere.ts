// SPDX-License-Identifier: AGPL-3.0-or-later

import type { Signal } from '@angular/core';
import { refusalKey, type UnknownRefusal, type UnreadPart } from '../errors/unknown-refusal';
import type { Feedback } from './feedback';

/**
 * The record an act is about: the one its toast named, which outlives the page's move to another, as it is now while
 * the page still shows it; the one on screen where the act was asked there.
 */
export function theOneNamed<T extends { readonly id: string }>(
  named: T | undefined,
  shown: T | null | undefined,
): T | null {
  return named === undefined || shown?.id === named.id ? (shown ?? null) : named;
}

/** What a facade keeps of its last failure, as far as saying it elsewhere needs. */
export interface KeepsError {
  readonly error: Signal<string | UnknownRefusal | UnreadPart | null>;
  clearError(): void;
}

/**
 * « Annuler » pressed on a toast that outlived its screen, and refused: the failure is said as a toast and taken off
 * the facade, whose screen now shows another record and would say it as that one's. Nothing more is said of a failure an
 * interceptor said already, which leaves no error. A record saved since is said in the sentence every record shares: a
 * feature words that beside the form it reads again, which this one's screen no longer shows.
 */
export function saidOfTheOneLeft(feedback: Feedback, prefix: string, facade: KeepsError): void {
  const error = facade.error();
  facade.clearError();
  if (error === null) return;
  if (error === 'record_changed') {
    feedback.failure('live.saved_since');
    return;
  }
  const { key, params } = refusalKey(prefix, error);
  feedback.failure(key, params);
}
