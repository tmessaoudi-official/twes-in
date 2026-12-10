// SPDX-License-Identifier: AGPL-3.0-or-later

import { requestState } from '../shared/feedback/request-state';
import { inject, Injectable } from '@angular/core';
import { Feedback } from '../shared/feedback/feedback';
import { DurationWords } from '../shared/i18n/duration-pipe';
import { RecordDeletes } from '../shared/records/record-deletes';
import { StepUp } from '../shared/step-up/step-up';
import { ImportApi, ImportNotKept, ImportRefused } from './import-api';
import { IMPORT_JOB_ENDS } from './import-types';
import type {
  ImportError,
  ImportGuide,
  ImportJob,
  ImportJobStatus,
  ImportMode,
  ImportNotation,
  ImportPairing,
  ImportRefusal,
  ImportReport,
  ImportRunSummary,
  ImportUndone,
  TextEncoding,
} from './import-types';
import { refusedFor, saidAlready, sessionLeft } from '../shared/errors/said-already';
import { sessionSignal } from '../shared/session/session-data';
import { refusalKey, type UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/**
 * What the import screen knows: the guide for the subject it is on, and the answer to the last run.
 *
 * A file that was not kept is not an error — it is the answer the person came for, so the refusal and the report are
 * held apart from `error`, which is for a request that never ran.
 */
@Injectable({ providedIn: 'root' })
export class ImportFacade {
  private readonly api = inject(ImportApi);
  private readonly feedback = inject(Feedback);
  private readonly durations = inject(DurationWords);
  private readonly stepUp = inject(StepUp);
  private readonly records = inject(RecordDeletes);

  private readonly guideSignal = sessionSignal<ImportGuide | null>(null);
  private readonly reportSignal = sessionSignal<ImportReport | null>(null);
  private readonly refusalSignal = sessionSignal<ImportRefusal | null>(null);
  private readonly state = requestState(codeOf);
  private readonly recentSignal = sessionSignal<readonly ImportRunSummary[]>([]);
  private readonly undoneSignal = sessionSignal<ImportUndone | null>(null);
  private readonly jobIdSignal = sessionSignal<string | null>(null);
  private readonly waitingSignal = sessionSignal<ImportJobStatus | null>(null);
  /** Counts the files sent or followed: a wait begun for an earlier one stops at its next turn. */
  private following = 0;
  /** What cuts each job's pause short, by job. */
  private readonly wakers = new Map<string, () => void>();

  readonly guide = this.guideSignal.asReadonly();
  readonly report = this.reportSignal.asReadonly();
  readonly refusal = this.refusalSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, which « Réessayer » answers; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  /** « Imports récents »: empty until read, and when the person may write none of the subjects imported. */
  readonly recent = this.recentSignal.asReadonly();
  /** What the last « Annuler cet import » did, until another file is chosen. */
  readonly undone = this.undoneSignal.asReadonly();
  /** The job sent or followed, which the address names so that a reload finds it; null when none. */
  readonly jobId = this.jobIdSignal.asReadonly();
  /** Where the job waited on stands, as last read: queued or running while the worker has it. */
  readonly waiting = this.waitingSignal.asReadonly();

  async load(companyId: string, subject: string): Promise<void> {
    this.forget();
    this.guideSignal.set(null);
    await this.state.read(async () =>
      this.guideSignal.set(await this.api.guide(companyId, subject)),
    );
  }

  /**
   * Reads the guide again where it stands, when what it is made of moved (the company's import settings, the platform's
   * row limit): never empty between, the last answer kept, a failure leaving the guide as it was, and an answer for a
   * subject the screen has left meanwhile dropped.
   */
  async reloadGuide(companyId: string, subject: string): Promise<void> {
    let guide: ImportGuide;
    try {
      guide = await this.api.guide(companyId, subject);
    } catch {
      // The guide on screen still holds; the next change or opening reads it again.
      return;
    }
    if (this.guideSignal()?.subject === guide.subject) this.guideSignal.set(guide);
  }

  /**
   * Previews the file, or imports it, on the worker: sends it, then waits for its job to end. Says so with a toast only
   * when something was actually stored.
   */
  async run(
    companyId: string,
    subject: string,
    file: File,
    mode: ImportMode,
    dryRun: boolean,
    switches: readonly string[] = [],
    encoding: TextEncoding | null = null,
    pairing: readonly ImportPairing[] = [],
    choices: Readonly<Record<string, string>> = {},
    notation: ImportNotation | null = null,
  ): Promise<void> {
    this.forget();
    const followed = this.following;
    await this.state.write(async () => {
      // A file changing a vendor's bank details waits for the person to prove who they are, then is sent again whole,
      // as a new job; a preview never asks (docs/SPEC.md § 7).
      const report = await this.stepUp.retrying(
        async () => {
          const id = await this.api.send(
            companyId,
            subject,
            file,
            mode,
            dryRun,
            switches,
            encoding,
            pairing,
            choices,
            notation,
          );
          if (followed !== this.following) return null;
          this.jobIdSignal.set(id);
          const job = await this.ended(companyId, id, followed);
          return job === null ? null : reportOf(job, 'step_up_required');
        },
        (error) => error instanceof ImportRefused && error.code === 'step_up_required',
        'step_up.intro_sensitive',
      );
      if (report !== null) await this.kept(companyId, report, true);
    }, this.notKept);
  }

  /**
   * Follows a job the address names, once the screen opens again: its report shown when it has ended, waited for while
   * it runs. Its file is no longer here, so a job ended asking a proof is sent again by the person.
   */
  async follow(companyId: string, subject: string, id: string): Promise<void> {
    this.forget();
    const followed = this.following;
    this.jobIdSignal.set(id);
    await this.state.write(async () => {
      let first: ImportJob;
      try {
        first = await this.api.job(companyId, id);
      } catch (error) {
        throw error instanceof ImportRefused && error.code === 'not_found'
          ? refusedFor(error, new ImportRefused('job_forgotten'))
          : error;
      }
      if (followed !== this.following) return;
      // An address naming another subject's job is not this screen's.
      if (first.subject !== subject) {
        this.jobIdSignal.set(null);
        return;
      }
      const job = endedJob(first) ? first : await this.ended(companyId, id, followed);
      if (job === null) return;
      // Said once: a job that had already ended said what it stored when it did.
      await this.kept(companyId, reportOf(job, 'step_up_resend'), !endedJob(first));
    }, this.notKept);
  }

  /** The jobs a live change named: each one waited on is read again at once rather than at its next turn. */
  heard(ids: readonly string[]): void {
    for (const id of ids) this.wakers.get(id)?.();
  }

  /**
   * Reads the job until it ends: at once, then after a pause that grows to `LONGEST_PAUSE_MS`, a live change naming it
   * cutting the pause short; a connection lost meanwhile only delays the next read, the job running on without the
   * screen. Null once the screen moved on to another file or subject.
   */
  private async ended(companyId: string, id: string, followed: number): Promise<ImportJob | null> {
    for (let pause = FIRST_PAUSE_MS; ; pause = Math.min(pause * 2, LONGEST_PAUSE_MS)) {
      let job: ImportJob | null = null;
      try {
        job = await this.api.job(companyId, id);
      } catch (error) {
        if (sessionLeft(error) || !(error instanceof ImportRefused) || error.code !== 'network') {
          throw error;
        }
      }
      if (followed !== this.following) return null;
      if (job !== null) {
        this.waitingSignal.set(job.status);
        if (endedJob(job)) return job;
      }
      await new Promise<void>((resume) => {
        const wake = (): void => {
          clearTimeout(timer);
          resume();
        };
        const timer = setTimeout(wake, pause);
        this.wakers.set(id, wake);
      });
      this.wakers.delete(id);
      if (followed !== this.following) return null;
    }
  }

  /** What the job's report says: kept, then stored or previewed; a stored one toasted when `say`. */
  private async kept(companyId: string, report: ImportReport, say: boolean): Promise<void> {
    this.reportSignal.set(report);
    if (report.committed) {
      if (say) {
        this.feedback.success('import.stored', {
          created: report.created.length,
          updated: report.updated.length,
        });
      }
      await this.loadRecent(companyId);
    }
  }

  /** A file read but not kept is no error: its report says, row by row, what stopped it. */
  private readonly notKept = {
    code: (error: unknown) => (error instanceof ImportNotKept ? null : codeOf(error)),
    failed: (error: unknown) => {
      if (!(error instanceof ImportNotKept)) return;
      this.reportSignal.set(error.report);
      this.refusalSignal.set(error.refusal);
    },
  };

  /** Reads « Imports récents » again; a list that cannot be read stays as it was, the page still working. */
  async loadRecent(companyId: string): Promise<void> {
    try {
      this.recentSignal.set(await this.api.recent(companyId));
    } catch {
      // failure-kept: the list is a convenience beside the import: the next import or undo reads it again.
    }
  }

  /**
   * « Annuler cet import », once who is at the screen is proved. What went to « Récemment supprimés » is put back whole
   * from the toast; an undo that sent nothing there (an opening stock) is corrected by importing the file again.
   * Answers whether the import was taken back.
   */
  async undo(companyId: string, runId: string): Promise<boolean> {
    // Its failure is said by a toast, not on the page: the page's error is left as it is.
    return this.state.marked(async () => {
      try {
        const undone = await this.stepUp.retrying(
          () => this.api.undo(companyId, runId),
          (error) => error instanceof ImportRefused && error.code === 'step_up_required',
          'step_up.intro_change',
        );
        this.reportSignal.set(null);
        this.refusalSignal.set(null);
        this.undoneSignal.set(undone);
        this.state.clearError();
        const removal = undone.removal;
        if (removal === null) {
          this.feedback.effect('import.undo.done', {}, 'corrigeable');
        } else {
          this.feedback.effect('import.undo.done', {}, 'annulable', {
            key: 'records.undo',
            run: () =>
              void this.records
                .restore(companyId, { id: removal })
                .then((back) => (back ? this.restored(companyId) : undefined)),
          });
        }
        await this.loadRecent(companyId);
        return true;
      } catch (error) {
        // An answer for a session that moved is not this one's; one an interceptor said is not said again.
        if (sessionLeft(error)) return false;
        if (!saidAlready(error)) {
          // `import_final` names the time to undo, the operator's.
          const said = refusalKey('import.errors', codeOf(error));
          this.feedback.failure(said.key, {
            duration: this.durations.recordsUndoable(),
            ...(error instanceof ImportRefused ? error.params : {}),
            ...said.params,
          });
        }
        await this.loadRecent(companyId);
        return false;
      }
    });
  }

  /** Drops the last answer, so a new file is never read beside the one before it. */
  forget(): void {
    // Whatever was waited on is no longer this screen's: its end, when it comes, is read by nobody.
    this.following += 1;
    for (const wake of this.wakers.values()) wake();
    this.jobIdSignal.set(null);
    this.waitingSignal.set(null);
    this.reportSignal.set(null);
    this.refusalSignal.set(null);
    this.undoneSignal.set(null);
  }

  /** The import stands again: what its undo said no longer holds. */
  private async restored(companyId: string): Promise<void> {
    this.undoneSignal.set(null);
    await this.loadRecent(companyId);
  }
}

/** The first pause before a job is read again, and the longest it grows to. */
const FIRST_PAUSE_MS = 1000;
const LONGEST_PAUSE_MS = 10_000;

function endedJob(job: ImportJob): boolean {
  return job.status !== 'queued' && job.status !== 'running';
}

/**
 * What a job ended with: its report, or the refusal its end names. A proof asked is `asked`: proved and sent again
 * where the screen still holds the file, said where it no longer does.
 */
function reportOf(job: ImportJob, asked: 'step_up_required' | 'step_up_resend'): ImportReport {
  if (job.status === 'done' && job.report !== null) return job.report;
  if (job.status === 'refused' && job.refusal !== null) throw new ImportNotKept(null, job.refusal);
  if (job.status === 'step_up_required') {
    // refusal-answer: none, the job's own end, read from an answer that was no refusal.
    throw new ImportRefused(asked);
  }
  const end = IMPORT_JOB_ENDS.find((known) => known === job.reason);
  // refusal-answer: none, the job's own end, read from an answer that was no refusal.
  throw new ImportRefused(end ?? (job.reason === null ? 'failed' : { unknown: job.reason }));
}

function codeOf(error: unknown): ImportError | UnknownRefusal {
  return error instanceof ImportRefused ? error.code : failureOf(error);
}
