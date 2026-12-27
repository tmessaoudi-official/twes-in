// SPDX-License-Identifier: AGPL-3.0-or-later

import { LatestRequest, requestState } from '../shared/feedback/request-state';
import { OpenSubject } from '../shared/feedback/open-subject';
import { computed, inject, Injectable } from '@angular/core';
import { Feedback } from '../shared/feedback/feedback';
import { DurationWords } from '../shared/i18n/duration-pipe';
import { RecordDeletes } from '../shared/records/record-deletes';
import { StepUp } from '../shared/step-up/step-up';
import { ImportApi, ImportNotKept, ImportRefused } from './import-api';
import {
  ACTING_ENDS,
  endedJob,
  type FollowedJob,
  IMPORT_JOB_ENDS,
  ImportJobs,
} from '../shared/import/import-jobs';
import { SayEffects } from '../shared/effects/effects-interceptor';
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
  private readonly jobs = inject(ImportJobs);
  private readonly effects = inject(SayEffects);

  private readonly guideSignal = sessionSignal<ImportGuide | null>(null);
  private readonly reportSignal = sessionSignal<ImportReport | null>(null);
  private readonly refusalSignal = sessionSignal<ImportRefusal | null>(null);
  private readonly state = requestState(codeOf);
  private readonly recentSignal = sessionSignal<readonly ImportRunSummary[]>([]);
  private readonly undoneSignal = sessionSignal<ImportUndone | null>(null);
  private readonly jobIdSignal = sessionSignal<string | null>(null);
  private readonly waitingSignal = sessionSignal<ImportJobStatus | null>(null);
  private readonly guideUnread = sessionSignal(false);
  private readonly jobUnread = sessionSignal(false);
  private readonly recents = new LatestRequest();
  /** The subject whose guide is held. */
  private readonly subject = new OpenSubject(() => this.guideSignal.set(null));
  /** Counts the files sent or followed: a wait begun for an earlier one stops at its next turn. */
  private following = 0;

  readonly guide = this.guideSignal.asReadonly();
  readonly report = this.reportSignal.asReadonly();
  readonly refusal = this.refusalSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /**
   * Whether « Réessayer » answers what `error` says: a read's failure, and the guide or the job left unread. A job is
   * read inside what is said as a write, whose refusal would hide the way to read again; an end the job was given is
   * no read, nor is a refused save.
   */
  readonly readFailed = computed(
    () =>
      this.state.readFailed() ||
      (this.state.error() !== null && (this.guideUnread() || this.jobUnread())),
  );
  /** « Imports récents »: empty until read, and when the person may write none of the subjects imported. */
  readonly recent = this.recentSignal.asReadonly();
  /** What the last « Annuler cet import » did, until another file is chosen. */
  readonly undone = this.undoneSignal.asReadonly();
  /** The job sent or followed, which the address names so that a reload finds it; null when none. */
  readonly jobId = this.jobIdSignal.asReadonly();
  /** Where the job waited on stands, as last read: queued or running while the worker has it. */
  readonly waiting = this.waitingSignal.asReadonly();

  async load(companyId: string, subject: string, holding = false): Promise<void> {
    this.forget();
    if (!holding) this.guideSignal.set(null);
    this.guideUnread.set(false);
    await this.state.read(
      () =>
        this.subject.open(
          subject,
          () => this.api.guide(companyId, subject),
          (guide) => this.guideRead(guide),
        ),
      { failed: () => this.guideUnread.set(true) },
    );
  }

  /**
   * Reads the guide again where it stands, when what it is made of moved (the company's import settings, the platform's
   * row limit): never empty between, the last answer kept, a failure leaving the guide as it was, and an answer for a
   * subject the screen has left meanwhile dropped.
   */
  async reloadGuide(companyId: string, subject: string): Promise<void> {
    try {
      await this.subject.again(
        subject,
        () => this.api.guide(companyId, subject),
        (guide) => this.guideRead(guide),
      );
    } catch (error) {
      // The guide on screen still holds; the next change or opening reads it again. With none on screen, this reading
      // took the place of the opening's own, and says its failure as it would.
      if (this.guideSignal() !== null || sessionLeft(error)) return;
      this.guideUnread.set(true);
      this.state.fail(error);
    }
  }

  private guideRead(guide: ImportGuide): void {
    this.guideSignal.set(guide);
    this.guideUnread.set(false);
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
    await this.state.writeAnswer(
      // A file changing a vendor's bank details waits for the person to prove who they are, then is sent again whole,
      // as a new job; a preview never asks (docs/SPEC.md § 7).
      () =>
        this.stepUp.retrying(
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
            // answer-order: checked just above, against the files sent or followed since.
            this.jobIdSignal.set(id);
            const ended = await this.ended(companyId, id, followed);
            return ended === null
              ? null
              : { ...ended, report: reportOf(ended.job, 'step_up_required') };
          },
          (error) => error instanceof ImportRefused && error.code === 'step_up_required',
          'step_up.intro_sensitive',
        ),
      {
        ...this.notKept,
        reread: async (report) => {
          if (report === null) return;
          await this.kept(companyId, report.report, report.first);
          if (report.first) this.effects.say(report.job.effects);
        },
      },
    );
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
      // write-steps: the job is read, then waited for: nothing is written here, and a job that stored nothing ends as
      // the refused write it was.
      let first: ImportJob;
      try {
        first = await this.api.job(companyId, id);
      } catch (error) {
        if (error instanceof ImportRefused && error.code === 'not_found') {
          throw refusedFor(error, new ImportRefused('job_forgotten'));
        }
        if (followed === this.following && !sessionLeft(error)) this.jobUnread.set(true);
        throw error;
      }
      if (followed !== this.following) return;
      // An address naming another subject's job is not this screen's.
      if (first.subject !== subject) {
        this.jobIdSignal.set(null);
        return;
      }
      // Said once: a job that had already ended said what it stored, and what that did beyond it, when it did.
      if (endedJob(first)) {
        await this.kept(companyId, reportOf(first, 'step_up_resend'), false);
        return;
      }
      const ended = await this.ended(companyId, id, followed);
      if (ended === null) return;
      await this.kept(companyId, reportOf(ended.job, 'step_up_resend'), ended.first);
      if (ended.first) this.effects.say(ended.job.effects);
    }, this.notKept);
  }

  /**
   * The job once ended, `first` unless another wait of this tab says it; null once the screen moved on to another file
   * or subject. Where it stands meanwhile is `waiting`.
   */
  private async ended(
    companyId: string,
    id: string,
    followed: number,
  ): Promise<FollowedJob<ImportJob> | null> {
    try {
      return await this.jobs.until(id, () => this.api.job(companyId, id), {
        still: () => followed === this.following,
        seen: (status) => this.waitingSignal.set(status),
        transient: lostConnection,
      });
    } catch (error) {
      // Only its reading fails here: the end a job was given is read from its answer, by `reportOf`.
      if (followed === this.following && !sessionLeft(error)) this.jobUnread.set(true);
      throw error;
    }
  }

  /**
   * What the job's report says: kept, then stored or previewed; a stored one toasted when `say`.
   *
   * answer-order: `ended` answers null once another file was sent or followed, so a report of one left never comes here.
   */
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
      await this.recents.take(
        () => this.api.recent(companyId),
        (recent) => this.recentSignal.set(recent),
      );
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
    const followed = this.following;
    return this.state.marked(async () => {
      // write-steps: the undo, then « Imports récents », whose failed read says nothing and changes no outcome.
      try {
        // The worker takes it back; a proof that lapsed before it ran is asked again, and the undo sent again.
        const ended = await this.stepUp.retrying(
          async () => {
            const id = await this.api.undo(companyId, runId);
            const job = await this.jobs.until(id, () => this.api.job(companyId, id), {
              transient: lostConnection,
            });
            return job === null ? null : { first: job.first, job: undoneOf(job.job) };
          },
          (error) => error instanceof ImportRefused && error.code === 'step_up_required',
          'step_up.intro_change',
        );
        // A second press waits on the same undo, which the first says.
        if (ended === null || !ended.first) return ended !== null;
        const { undone, effects } = ended.job;
        // Another file chosen while the worker took this one back keeps its own report on screen.
        if (followed === this.following) {
          this.reportSignal.set(null);
          this.refusalSignal.set(null);
          // answer-order: checked just above.
          this.undoneSignal.set(undone);
          // Its job goes on saying the import was stored: a reload following it would show it as standing.
          this.jobIdSignal.set(null);
          this.state.clearError();
        }
        const removal = undone.removal;
        if (removal === null) {
          this.feedback.effect('import.undo.done', {}, 'corrigeable');
        } else {
          this.feedback.effect('import.undo.done', {}, 'annulable', {
            key: 'records.undo',
            run: () =>
              void this.records
                .restore(companyId, { id: removal, kind: 'import' })
                .then((back) => (back ? this.restored(companyId) : undefined)),
          });
        }
        this.effects.say(effects);
        await this.loadRecent(companyId);
        return true;
      } catch (error) {
        // An answer for a session that moved is not this one's; one an interceptor said is not said again.
        if (sessionLeft(error)) return false;
        if (!saidAlready(error)) {
          const code = codeOf(error);
          // The ends any job may meet are worded as an undo's; `import_final` names the time to undo, the operator's.
          const said = ACTING_ENDS.some((end) => end === code)
            ? { key: `import.undo.ends.${String(code)}`, params: {} }
            : refusalKey('import.errors', code);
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
    this.jobs.stopAsking();
    this.jobIdSignal.set(null);
    this.waitingSignal.set(null);
    this.jobUnread.set(false);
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

/**
 * What an undo's job ended with: what it took back and what that did beyond it, or the refusal its end names, the stock
 * standing since with where it stands.
 */
function undoneOf(job: ImportJob): {
  readonly undone: ImportUndone;
  readonly effects: ImportJob['effects'];
} {
  if (job.status === 'done' && job.undone !== null)
    return { undone: job.undone, effects: job.effects };
  if (job.status === 'step_up_required') {
    // refusal-answer: none, the job's own end, read from an answer that was no refusal.
    throw new ImportRefused('step_up_required');
  }
  const end = IMPORT_JOB_ENDS.find((known) => known === job.reason);
  // refusal-answer: none, the job's own end, read from an answer that was no refusal.
  throw new ImportRefused(
    end ?? (job.reason === null ? 'failed' : { unknown: job.reason }),
    job.stands === null ? {} : { places: job.stands },
  );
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

/** A connection lost while a job is waited on only delays the next read; an answer for a session that moved does not. */
function lostConnection(error: unknown): boolean {
  return !sessionLeft(error) && error instanceof ImportRefused && error.code === 'network';
}

function codeOf(error: unknown): ImportError | UnknownRefusal {
  return error instanceof ImportRefused ? error.code : failureOf(error);
}
