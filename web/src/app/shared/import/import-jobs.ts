// SPDX-License-Identifier: AGPL-3.0-or-later

import { DestroyRef, inject, Injectable } from '@angular/core';
import type { SaidEffect } from '../effects/effects';
import { isUnreachable } from '../errors/unknown-refusal-api';
import { LiveChanges } from '../realtime/live-changes';

/** The live change the worker says a job's end as, to the tab of whoever sent it. */
export const IMPORT_JOB_KIND = 'import_job';

/** What a job runs on the worker: a file read, an import taken back, the bin putting back what an undo took, a list's file. */
export type ImportJobKind = 'run' | 'undo' | 'restore' | 'export';

/** Where a job stands: waiting for the worker, running, or one of its four ends. */
export type ImportJobStatus =
  'queued' | 'running' | 'done' | 'refused' | 'step_up_required' | 'failed';

/** Why the worker ended a job without its report, as the API names it (`RunImportJob`, `NoLongerActing`). */
export const IMPORT_JOB_ENDS = [
  'not_a_member',
  'company_closed',
  'subscription_read_only',
  'subscription_locked',
  'worker_stopped',
  'failed',
  'not_found',
  'import_undone',
  'import_final',
  'import_stock_stands',
  'removal_restored',
  'removal_final',
  'restore_conflict',
  'restore_stock_stands',
] as const;
export type ImportJobEnd = (typeof IMPORT_JOB_ENDS)[number];

/**
 * The ends any job may meet whatever it runs: its person no longer acting there, the worker stopping, a failure, a
 * module switched off since. Each kind words them as its own (« Rien n'est importé », « annulé », « remis »).
 */
export const ACTING_ENDS = [
  'not_a_member',
  'company_closed',
  'subscription_read_only',
  'subscription_locked',
  'worker_stopped',
  'failed',
  'not_found',
] as const satisfies readonly ImportJobEnd[];

/** A job as the API answers it, its report left for the screen that sent it to read. */
export interface ImportJobState {
  readonly id: string;
  readonly kind: ImportJobKind;
  readonly subject: string;
  readonly status: ImportJobStatus;
  /** Why it ended as it did, for an end with no report. */
  readonly reason: string | null;
  /** What came of it once done, or what its refusal names. */
  readonly report: Readonly<Record<string, unknown>> | null;
  /** What the work did beyond its subject, said by whoever saw it end. */
  readonly effects: readonly SaidEffect[];
}

/** Where stock others stand on since keeps an undo or its restore refused: each product at its place, « reference (place) ». */
export function placesOf(answer: Readonly<Record<string, unknown>> | null): string {
  const stands = Array.isArray(answer?.['stands'])
    ? (answer['stands'] as Record<string, unknown>[])
    : [];
  return stands
    .map((stand) => `${String(stand['reference'])} (${String(stand['location'])})`)
    .join(', ');
}

/** A job waited on to its end; `first` for the one wait that says it, a second press waiting on the same job silent. */
export interface FollowedJob<T> {
  readonly job: T;
  readonly first: boolean;
}

/** How a screen waits: while `still` holds, hearing where the job stands, a `transient` failure only delaying a read. */
export interface Waiting {
  readonly still?: () => boolean;
  readonly seen?: (status: ImportJobStatus) => void;
  readonly transient?: (error: unknown) => boolean;
}

export function endedJob(job: Pick<ImportJobState, 'status'>): boolean {
  return job.status !== 'queued' && job.status !== 'running';
}

interface Wait {
  ended: Promise<unknown>;
  /** Whether each waiter still wants the end: the reads stop once none does. */
  readonly interested: Set<() => boolean>;
  readonly seers: Set<(status: ImportJobStatus) => void>;
  wake: () => void;
}

/**
 * Waits on a job to its end: read at once, then after a pause that grows to `LONGEST_PAUSE_MS`, the live change naming
 * it cutting the pause short. The realtime connection reads nothing again after a reconnect, so the reads go on beside
 * it; a connection lost meanwhile only delays the next read, the job running on without the screen. One wait per job:
 * a second press answered the same job waits on the first wait, and only the first says its end. Each screen reads its
 * jobs through its own reader, which words its refusals; a job is only ever waited on by the screen of its kind.
 */
@Injectable({ providedIn: 'root' })
export class ImportJobs {
  private readonly waits = new Map<string, Wait>();

  constructor() {
    // reconnect-read: a waited job is read again on its own backoff, its live change only cutting the wait short.
    inject(LiveChanges).on(
      [IMPORT_JOB_KIND],
      (changes) => this.heard(changes.flatMap((change) => (change.id === null ? [] : [change.id]))),
      inject(DestroyRef),
    );
  }

  /**
   * The job once ended, or null once no waiter wants it any more (`still`, asked at every turn and when `stopAsking`
   * wakes the reads).
   */
  async until<T extends { readonly status: ImportJobStatus }>(
    id: string,
    read: () => Promise<T>,
    { still = () => true, seen = () => undefined, transient = isUnreachable }: Waiting = {},
  ): Promise<FollowedJob<T> | null> {
    const open = this.waits.get(id);
    const wait = open ?? this.started(id, read, transient);
    wait.interested.add(still);
    wait.seers.add(seen);
    try {
      const job = (await wait.ended) as T | null;
      return job === null || !still() ? null : { job, first: open === undefined };
    } finally {
      wait.interested.delete(still);
      wait.seers.delete(seen);
    }
  }

  /** The jobs a live change named: each one waited on is read again at once rather than at its next turn. */
  heard(ids: readonly string[]): void {
    for (const id of ids) this.waits.get(id)?.wake();
  }

  /** Wakes every wait, so one no waiter wants any more stops at once rather than at its next turn. */
  stopAsking(): void {
    for (const wait of this.waits.values()) wait.wake();
  }

  private started<T extends { readonly status: ImportJobStatus }>(
    id: string,
    read: () => Promise<T>,
    transient: (error: unknown) => boolean,
  ): Wait {
    const wait: Wait = {
      ended: Promise.resolve(null),
      interested: new Set(),
      seers: new Set(),
      wake: () => undefined,
    };
    const wanted = (): boolean => [...wait.interested].some((still) => still());
    const reads = async (): Promise<T | null> => {
      try {
        for (let pause = FIRST_PAUSE_MS; ; pause = Math.min(pause * 2, LONGEST_PAUSE_MS)) {
          let job: T | null = null;
          try {
            job = await read();
          } catch (error) {
            if (!transient(error)) throw error;
          }
          if (!wanted()) return null;
          if (job !== null) {
            for (const seen of wait.seers) seen(job.status);
            if (endedJob(job)) return job;
          }
          await new Promise<void>((resume) => {
            const timer = setTimeout(() => wait.wake(), pause);
            wait.wake = () => {
              clearTimeout(timer);
              wait.wake = () => undefined;
              resume();
            };
          });
          if (!wanted()) return null;
        }
      } finally {
        this.waits.delete(id);
      }
    };
    this.waits.set(id, wait);
    // The waiter that started it is added before the first read is answered, which awaits at least one turn.
    wait.ended = reads();
    return wait;
  }
}

/** The first pause before a job is read again, and the longest it grows to. */
const FIRST_PAUSE_MS = 1000;
const LONGEST_PAUSE_MS = 10_000;
