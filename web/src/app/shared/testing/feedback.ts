// SPDX-License-Identifier: AGPL-3.0-or-later

import { type Provider, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import type { ActionKind } from '../actions/screen-action';
import { Feedback, type FeedbackAction } from '../feedback/feedback';
import { RequestActivity } from '../feedback/request-activity';

/** A Feedback a spec can read back: every toast it was asked for, in order. */
export class RecordedFeedback extends Feedback {
  readonly said: {
    kind: 'success' | 'notice' | 'failure';
    key: string;
    params?: Record<string, unknown>;
    action?: FeedbackAction;
    effect?: ActionKind;
  }[] = [];

  success(key: string, params?: Record<string, unknown>, action?: FeedbackAction): void {
    this.said.push({ kind: 'success', key, params, ...(action === undefined ? {} : { action }) });
  }

  effect(
    key: string,
    params: Record<string, unknown>,
    kind: ActionKind,
    action?: FeedbackAction,
  ): void {
    this.said.push({
      kind: 'success',
      key,
      params,
      effect: kind,
      ...(action === undefined ? {} : { action }),
    });
  }

  notice(key: string, params?: Record<string, unknown>): void {
    this.said.push({ kind: 'notice', key, params });
  }

  failure(key: string, params?: Record<string, unknown>): void {
    this.said.push({ kind: 'failure', key, params });
  }
}

/**
 * For a spec rendering a page that carries the activity bar (the shell, every signed-out page) or reports an
 * outcome: nothing is waited for, and toasts are recorded instead of shown. Inject `Feedback` as `RecordedFeedback`
 * to read them.
 */
export function provideQuietFeedback(): Provider[] {
  return [
    { provide: Feedback, useClass: RecordedFeedback },
    {
      provide: RequestActivity,
      useValue: {
        busy: signal(false),
        slow: signal(false),
        unavailable: signal(false),
        retryIn: signal(null),
        offline: signal(false),
        sessionExpired: signal(false),
        sessionEnd: signal(null),
        retryNow: () => undefined,
        acknowledgeExpiry: () => undefined,
        quiet: () => false,
        quietly: <T>(work: () => Promise<T>) => work(),
      },
    },
  ];
}

/** The keys of the success toasts a spec's page has asked for so far, in order (needs `provideQuietFeedback()`). */
export function successToasts(): string[] {
  return (TestBed.inject(Feedback) as RecordedFeedback).said
    .filter((toast) => toast.kind === 'success')
    .map((toast) => toast.key);
}

/** The notices a spec's page has given so far, as `key` and its parameters, in order (needs `provideQuietFeedback()`). */
export function noticeToasts(): { key: string; params?: Record<string, unknown> }[] {
  return (TestBed.inject(Feedback) as RecordedFeedback).said
    .filter((toast) => toast.kind === 'notice')
    .map(({ key, params }) => (params === undefined ? { key } : { key, params }));
}

/** The keys of the failure toasts a spec's page has asked for so far, in order (needs `provideQuietFeedback()`). */
export function failureToasts(): string[] {
  return (TestBed.inject(Feedback) as RecordedFeedback).said
    .filter((toast) => toast.kind === 'failure')
    .map((toast) => toast.key);
}

/** The failures a spec's page has said so far, as `key` and its parameters, in order (needs `provideQuietFeedback()`). */
export function failuresSaid(): { key: string; params?: Record<string, unknown> }[] {
  return (TestBed.inject(Feedback) as RecordedFeedback).said
    .filter((toast) => toast.kind === 'failure')
    .map(({ key, params }) => (params === undefined ? { key } : { key, params }));
}

/** The consequential actions a spec's page has reported, as `key:kind` (needs `provideQuietFeedback()`). */
export function effectToasts(): string[] {
  return (TestBed.inject(Feedback) as RecordedFeedback).said
    .filter((toast) => toast.effect !== undefined)
    .map((toast) => `${toast.key}:${toast.effect}`);
}

/** What each consequential action's toast was handed to say, in order (needs `provideQuietFeedback()`). */
export function effectsSaid(): { key: string; params: Record<string, unknown> }[] {
  return (TestBed.inject(Feedback) as RecordedFeedback).said
    .filter((toast) => toast.effect !== undefined)
    .map(({ key, params }) => ({ key, params: params ?? {} }));
}

/** The next step the last toast offered, or null (needs `provideQuietFeedback()`). */
export function offeredNext(): FeedbackAction | null {
  return (TestBed.inject(Feedback) as RecordedFeedback).said.at(-1)?.action ?? null;
}
