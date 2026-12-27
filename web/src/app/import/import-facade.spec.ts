// SPDX-License-Identifier: AGPL-3.0-or-later

import { TestBed } from '@angular/core/testing';
import { refusedFor } from '../shared/errors/said-already';
import { SessionLeft } from '../shared/session/session-left';
import { refusedByTheDemo } from '../shared/testing/said-answers';
import { provideTranslateService, TranslateService } from '@ngx-translate/core';
import { WEB_PARAMETERS_UNTIL_TOLD, WebParameters } from '../shared/build/web-parameters';
import { Feedback } from '../shared/feedback/feedback';
import { StepUp } from '../shared/step-up/step-up';
import { RecordDeletes } from '../shared/records/record-deletes';
import {
  effectToasts,
  failureToasts,
  offeredNext,
  provideQuietFeedback,
  type RecordedFeedback,
} from '../shared/testing/feedback';
import { ImportApi, ImportNotKept, ImportRefused } from './import-api';
import { UNKNOWN_REFUSAL } from '../shared/errors/unknown-refusal';
import { ImportFacade } from './import-facade';
import type { ImportJob, ImportReport, ImportUndone } from './import-types';
import { SayEffects } from '../shared/effects/effects-interceptor';
import type { SaidEffect } from '../shared/effects/effects';
import { ImportJobs } from '../shared/import/import-jobs';

// The proof dialog is answered by the test; `retrying` itself is StepUp's own.
const stepUp = Object.assign(Object.create(StepUp.prototype) as StepUp, {
  request: vi.fn<(intro?: string) => Promise<boolean>>(),
});

describe('ImportFacade', () => {
  const api = {
    guide: vi.fn(),
    /** The worker, played: what it answers is what the file's job ends with, or the sending's own refusal. */
    run: vi.fn(),
    send: vi.fn(),
    job: vi.fn(),
    templateUrl: vi.fn(),
    recent: vi.fn(),
    undo: vi.fn(),
  };
  let jobs: Map<string, ImportJob>;
  const ended = (id: string, subject: string, end: Partial<ImportJob>): ImportJob => ({
    id,
    kind: 'run',
    subject,
    status: 'done',
    reason: null,
    report: null,
    refusal: null,
    undone: null,
    stands: null,
    effects: [],
    ...end,
  });
  const records = {
    restore:
      vi.fn<(companyId: string, removal: { id: string; kind: 'import' }) => Promise<boolean>>(),
  };
  /** What the work did beyond its subject, as the sayers would hear it. */
  const effects = { say: vi.fn<(said: readonly SaidEffect[]) => void>() };
  const margin: SaidEffect = { kind: 'product.margin_moved', id: 'p1', params: {} };
  let facade: ImportFacade;

  const report = (rejected: ImportReport['rejected']): ImportReport => ({
    committed: false,
    run: null,
    created: [],
    updated: [],
    rejected,
    notes: [],
    alreadyImportedAt: null,
    encoding: null,
    changes: [],
    unchanged: [],
  });

  beforeEach(() => {
    api.guide.mockReset();
    api.run.mockReset();
    jobs = new Map();
    // A report is a job done; a file refused whole, a job refused; a proof asked, a job ending so; any other refusal
    // is the sending's, before a job is kept.
    api.send.mockReset().mockImplementation(async (...args: unknown[]) => {
      const id = `j${jobs.size + 1}`;
      const subject = args[1] as string;
      try {
        jobs.set(id, ended(id, subject, { report: (await api.run(...args)) as ImportReport }));
      } catch (error) {
        if (error instanceof ImportNotKept) {
          jobs.set(
            id,
            ended(
              id,
              subject,
              error.refusal === null
                ? { report: error.report }
                : { status: 'refused', refusal: error.refusal },
            ),
          );
        } else if (error instanceof ImportRefused && error.code === 'step_up_required') {
          jobs.set(
            id,
            ended(id, subject, { status: 'step_up_required', reason: 'step_up_required' }),
          );
        } else {
          throw error;
        }
      }
      return id;
    });
    api.job.mockReset().mockImplementation(async (_companyId: string, id: string) => {
      const job = jobs.get(id);
      if (job === undefined) throw new ImportRefused('not_found');
      return job;
    });
    api.recent.mockReset().mockResolvedValue([]);
    api.undo.mockReset();
    records.restore.mockReset();
    effects.say.mockReset();
    TestBed.configureTestingModule({
      providers: [
        ...provideQuietFeedback(),
        provideTranslateService({ lang: 'fr', fallbackLang: 'fr' }),
        { provide: ImportApi, useValue: api },
        { provide: StepUp, useValue: stepUp },
        { provide: RecordDeletes, useValue: records },
        { provide: SayEffects, useValue: effects },
      ],
    });
    facade = TestBed.inject(ImportFacade);
  });

  describe('reading the guide again', () => {
    const guide = (subject: string, maxRows: number) => ({
      subject,
      identity: ['reference'],
      updates: true,
      maxRows,
      columns: [],
      switches: [],
      lastPairing: [],
      reusesLastPairing: true,
      csvEncoding: null,
      notation: { decimalMark: 'auto' as const, dayOrder: 'day_first' as const },
    });

    it('replaces the guide in place, never showing none between, and keeps the last answer', async () => {
      api.guide.mockResolvedValueOnce(guide('products', 2000));
      await facade.load('c1', 'products');
      api.run.mockRejectedValueOnce(new ImportNotKept(report([]), null));
      await facade.run('c1', 'products', new File(['x'], 'p.csv'), 'create', true);
      let answer!: (value: unknown) => void;
      api.guide.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));

      const reading = facade.reloadGuide('c1', 'products');
      expect(facade.guide()?.maxRows).toBe(2000);
      answer(guide('products', 3000));
      await reading;

      expect(facade.guide()?.maxRows).toBe(3000);
      expect(facade.report()).not.toBeNull();
      expect(facade.error()).toBeNull();
    });

    it('read again on a failure, holds the guide on screen until the answer and drops the failure said', async () => {
      api.guide.mockResolvedValueOnce(guide('products', 2000));
      await facade.load('c1', 'products');
      api.run.mockRejectedValueOnce(new ImportRefused('failed'));
      await facade.run('c1', 'products', new File(['x'], 'p.csv'), 'create', true);
      expect(facade.error()).not.toBeNull();
      let answer!: (value: unknown) => void;
      api.guide.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));

      const reading = facade.load('c1', 'products', true);
      expect(facade.guide()?.maxRows).toBe(2000);
      expect(facade.error()).toBeNull();
      answer(guide('products', 3000));
      await reading;

      expect(facade.guide()?.maxRows).toBe(3000);
    });

    it('keeps the guide it has when it cannot be read again, saying nothing', async () => {
      api.guide.mockResolvedValueOnce(guide('products', 2000));
      await facade.load('c1', 'products');
      api.guide.mockRejectedValueOnce(new Error('offline'));

      await facade.reloadGuide('c1', 'products');

      expect(facade.guide()?.maxRows).toBe(2000);
      expect(facade.error()).toBeNull();
    });

    it('drops an answer for a subject the screen has left meanwhile', async () => {
      api.guide.mockResolvedValueOnce(guide('products', 2000));
      await facade.load('c1', 'products');
      let late!: (value: unknown) => void;
      api.guide.mockReturnValueOnce(new Promise((resolve) => (late = resolve)));
      const reading = facade.reloadGuide('c1', 'products');
      api.guide.mockResolvedValueOnce(guide('customers', 500));
      await facade.load('c1', 'customers');

      late(guide('products', 3000));
      await reading;

      expect(facade.guide()?.subject).toBe('customers');
    });
  });

  /** A file the rules would not keep is the answer the person came for, not a failure of the request. */
  it('holds a rejected run as the report, and leaves the error clear', async () => {
    const rejected = report([
      { line: 3, column: 'number', code: 'already_exists', params: {}, message: 'Already.' },
    ]);
    api.run.mockRejectedValue(new ImportNotKept(rejected, null));

    await facade.run('c1', 'customers', new File(['x'], 'f.csv'), 'create', false);

    expect(facade.report()).toEqual(rejected);
    expect(facade.error()).toBeNull();
    expect(facade.busy()).toBe(false);
  });

  it('holds a file refused whole as the refusal, with no report beside it', async () => {
    api.run.mockRejectedValue(
      new ImportNotKept(null, {
        reason: 'too_many_rows',
        columns: [],
        limit: 2000,
        encoding: 'utf-8',
      }),
    );

    await facade.run('c1', 'customers', new File(['x'], 'f.csv'), 'create', false);

    expect(facade.refusal()?.reason).toBe('too_many_rows');
    expect(facade.report()).toBeNull();
    expect(facade.error()).toBeNull();
  });

  it('says what was stored, and only when something was', async () => {
    api.run.mockResolvedValueOnce({
      committed: false,
      run: null,
      created: [2],
      updated: [],
      rejected: [],
      notes: [],
      alreadyImportedAt: null,
      encoding: null,
    });
    await facade.run('c1', 'customers', new File(['x'], 'f.csv'), 'create', true);
    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([]);

    api.run.mockResolvedValueOnce({
      committed: true,
      run: 'r1',
      created: [2],
      updated: [3],
      rejected: [],
      notes: [],
      alreadyImportedAt: null,
      encoding: null,
    });
    await facade.run('c1', 'customers', new File(['x'], 'f.csv'), 'create', false);

    expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([
      { kind: 'success', key: 'import.stored', params: { created: 1, updated: 1 } },
    ]);
  });

  /** What the file did beyond its rows (a margin a new cost moved) is said once the job is done, by the run waiting. */
  it('says what the import did beyond its subject once, when its job ends', async () => {
    api.send.mockImplementationOnce(async () => {
      jobs.set(
        'j1',
        ended('j1', 'products', {
          report: { ...report([]), committed: true, run: 'r1', created: [2] },
          effects: [margin],
        }),
      );
      return 'j1';
    });

    await facade.run('c1', 'products', new File(['x'], 'f.csv'), 'create', false);

    expect(effects.say).toHaveBeenCalledExactlyOnceWith([margin]);
  });

  it('hands the switches ticked to the API with the run', async () => {
    api.run.mockResolvedValueOnce(report([]));
    const file = new File(['x'], 'f.csv');

    await facade.run('c1', 'opening-stock', file, 'upsert', true, ['recount'], null, [], {
      unreachable_gross: 'above',
    });

    expect(api.run).toHaveBeenCalledWith(
      'c1',
      'opening-stock',
      file,
      'upsert',
      true,
      ['recount'],
      null,
      [],
      { unreachable_gross: 'above' },
      null,
    );
  });

  it('hands the encoding chosen for a CSV to the API with the run', async () => {
    api.run.mockResolvedValueOnce(report([]));
    const file = new File(['x'], 'f.csv');

    await facade.run('c1', 'customers', file, 'create', true, [], 'windows-1256');

    expect(api.run).toHaveBeenCalledWith(
      'c1',
      'customers',
      file,
      'create',
      true,
      [],
      'windows-1256',
      [],
      {},
      null,
    );
  });

  it('hands the pairing of the file’s headings to the API with the run', async () => {
    api.run.mockResolvedValueOnce(report([]));
    const file = new File(['x'], 'f.csv');
    const pairing = [{ heading: 'Réf. client', column: 'number' }];

    await facade.run('c1', 'customers', file, 'create', true, [], null, pairing);

    expect(api.run).toHaveBeenCalledWith(
      'c1',
      'customers',
      file,
      'create',
      true,
      [],
      null,
      pairing,
      {},
      null,
    );
  });

  it('keeps a request that never ran as an error, and drops the answer before it', async () => {
    api.run.mockRejectedValueOnce(new ImportNotKept(report([]), null));
    await facade.run('c1', 'customers', new File(['x'], 'f.csv'), 'create', true);
    expect(facade.report()).not.toBeNull();

    api.run.mockRejectedValueOnce(new ImportRefused('not_found'));
    await facade.run('c1', 'customers', new File(['x'], 'f.csv'), 'create', true);

    expect(facade.error()).toBe('not_found');
    expect(facade.report()).toBeNull();
  });

  // docs/SPEC.md § 7, the step-up list: a file changing a vendor's bank details waits for the proof, then goes again whole.
  it('asks for the proof the API wants, then sends the same file again', async () => {
    stepUp.request.mockReset().mockResolvedValue(true);
    const kept = { ...report([]), committed: true, run: 'r1', updated: [2] };
    api.run
      .mockRejectedValueOnce(new ImportRefused('step_up_required'))
      .mockResolvedValueOnce(kept);
    const file = new File(['x'], 'vendors.csv');

    await facade.run('c1', 'vendors', file, 'upsert', false);

    expect(stepUp.request).toHaveBeenCalledWith('step_up.intro_sensitive');
    expect(api.run).toHaveBeenCalledTimes(2);
    expect(api.run).toHaveBeenLastCalledWith(
      'c1',
      'vendors',
      file,
      'upsert',
      false,
      [],
      null,
      [],
      {},
      null,
    );
    expect(facade.report()).toEqual(kept);
  });

  it('says nothing was kept when the person does not give the proof', async () => {
    stepUp.request.mockReset().mockResolvedValue(false);
    api.run.mockRejectedValue(new ImportRefused('step_up_required'));

    await facade.run('c1', 'vendors', new File(['x'], 'vendors.csv'), 'upsert', false);

    expect(facade.error()).toBe('step_up_required');
    expect(facade.report()).toBeNull();
    expect(api.run).toHaveBeenCalledTimes(1);
  });

  describe('waiting on the worker', () => {
    const done = { ...report([]), committed: true, run: 'r1', created: [2] };
    const file = (): File => new File(['x'], 'f.csv');
    /** Each read of the job answers the next of these, the last one standing. */
    function reads(...answers: (Partial<ImportJob> | Error)[]): void {
      api.send.mockReset().mockResolvedValue('j1');
      let read = 0;
      api.job.mockReset().mockImplementation(async () => {
        const answer = answers[Math.min(read++, answers.length - 1)];
        if (answer instanceof Error) throw answer;
        return ended('j1', 'customers', answer);
      });
    }

    afterEach(() => vi.useRealTimers());

    it('names the job sent and where it stands, and reads it at once when a live change names it', async () => {
      reads({ status: 'queued' }, { report: done });

      const running = facade.run('c1', 'customers', file(), 'create', false);
      await vi.waitFor(() => expect(api.job).toHaveBeenCalledTimes(1));
      expect(facade.jobId()).toBe('j1');
      expect(facade.waiting()).toBe('queued');
      expect(facade.busy()).toBe(true);
      TestBed.inject(ImportJobs).heard(['j0', 'j1']);
      await running;

      expect(facade.report()).toEqual(done);
      expect(facade.busy()).toBe(false);
      expect((TestBed.inject(Feedback) as RecordedFeedback).said.map((toast) => toast.key)).toEqual(
        ['import.stored'],
      );
    });

    it('reads the job again on its own when no live change comes, the pause growing', async () => {
      vi.useFakeTimers();
      reads({ status: 'queued' }, { status: 'running' }, { report: done });

      const running = facade.run('c1', 'customers', file(), 'create', false);
      await vi.advanceTimersByTimeAsync(999);
      expect(api.job).toHaveBeenCalledTimes(1);
      await vi.advanceTimersByTimeAsync(1);
      expect(api.job).toHaveBeenCalledTimes(2);
      expect(facade.waiting()).toBe('running');
      await vi.advanceTimersByTimeAsync(1999);
      expect(api.job).toHaveBeenCalledTimes(2);
      await vi.advanceTimersByTimeAsync(1);
      await running;

      expect(facade.report()).toEqual(done);
    });

    it('offers to read again the job of a file sent that could not be read to its end, never to send it twice', async () => {
      reads({ status: 'running' }, new ImportRefused({ unknown: '500' }));
      const running = facade.run('c1', 'customers', file(), 'create', false);
      await vi.waitFor(() => expect(api.job).toHaveBeenCalledTimes(1));
      TestBed.inject(ImportJobs).heard(['j1']);
      await running;
      expect([facade.error(), facade.readFailed()]).toEqual([{ unknown: '500' }, true]);
      expect(facade.jobId()).toBe('j1');

      // The sending refused is no read: another press sends it.
      api.send.mockRejectedValueOnce(new ImportRefused('network'));
      await facade.run('c1', 'customers', file(), 'create', false);
      expect([facade.error(), facade.readFailed()]).toEqual(['network', false]);
    });

    it('goes on waiting through a connection lost, the job running on without the screen', async () => {
      reads(new ImportRefused('network'), { report: done });

      const running = facade.run('c1', 'customers', file(), 'create', false);
      await vi.waitFor(() => expect(api.job).toHaveBeenCalledTimes(1));
      TestBed.inject(ImportJobs).heard(['j1']);
      await running;

      expect(facade.report()).toEqual(done);
      expect(facade.error()).toBeNull();
    });

    it('stops waiting on an answer for a session that moved, saying nothing', async () => {
      reads(
        refusedFor(
          new SessionLeft('/api/companies/c1/import-jobs/j1'),
          new ImportRefused('network'),
        ),
      );

      await facade.run('c1', 'customers', file(), 'create', false);

      expect(api.job).toHaveBeenCalledTimes(1);
      expect(facade.error()).toBeNull();
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([]);
    });

    it.each([
      ['not_a_member', 'not_a_member'],
      ['company_closed', 'company_closed'],
      ['subscription_locked', 'subscription_locked'],
      ['worker_stopped', 'worker_stopped'],
      ['failed', 'failed'],
    ] as const)('says a job the worker ended as %s', async (reason, said) => {
      reads({
        status: reason === 'worker_stopped' || reason === 'failed' ? 'failed' : 'refused',
        reason,
      });

      await facade.run('c1', 'customers', file(), 'create', false);

      expect(facade.error()).toBe(said);
      expect(facade.report()).toBeNull();
    });

    it('says an end it has no words for by its code', async () => {
      reads({ status: 'refused', reason: 'a_later_reason' });

      await facade.run('c1', 'customers', file(), 'create', false);

      expect(facade.error()).toEqual({ unknown: 'a_later_reason' });
    });

    it('lets go of a job once another file is chosen: its end is said nowhere', async () => {
      reads({ status: 'running' }, { report: done });
      const running = facade.run('c1', 'customers', file(), 'create', false);
      await vi.waitFor(() => expect(api.job).toHaveBeenCalledTimes(1));

      facade.forget();
      await running;

      expect(api.job).toHaveBeenCalledTimes(1);
      expect(facade.jobId()).toBeNull();
      expect(facade.report()).toBeNull();
      expect(facade.busy()).toBe(false);
      expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([]);
    });

    it('sends the file again as a new job once proved, for a job that asked the proof', async () => {
      stepUp.request.mockReset().mockResolvedValue(true);
      api.send.mockReset().mockResolvedValueOnce('j1').mockResolvedValueOnce('j2');
      api.job
        .mockReset()
        .mockImplementation(async (_companyId: string, id: string) =>
          ended(id, 'vendors', id === 'j1' ? { status: 'step_up_required' } : { report: done }),
        );

      await facade.run('c1', 'vendors', new File(['x'], 'vendors.csv'), 'upsert', false);

      expect(api.send).toHaveBeenCalledTimes(2);
      expect(facade.jobId()).toBe('j2');
      expect(facade.report()).toEqual(done);
    });

    describe('a job the address names', () => {
      it('shows what an ended job kept, without saying again what it stored or did', async () => {
        reads({ report: done, effects: [margin] });

        await facade.follow('c1', 'customers', 'j1');

        expect(effects.say).not.toHaveBeenCalled();

        expect(facade.jobId()).toBe('j1');
        expect(facade.report()).toEqual(done);
        expect((TestBed.inject(Feedback) as RecordedFeedback).said).toEqual([]);
        expect(api.recent).toHaveBeenCalledWith('c1');
      });

      it('waits for a job still running, and says what it stored when it ends', async () => {
        reads({ status: 'running' }, { report: done, effects: [margin] });

        const following = facade.follow('c1', 'customers', 'j1');
        await vi.waitFor(() => expect(api.job).toHaveBeenCalledTimes(2));
        TestBed.inject(ImportJobs).heard(['j1']);
        await following;

        expect(facade.report()).toEqual(done);
        expect(effects.say).toHaveBeenCalledExactlyOnceWith([margin]);
        expect(
          (TestBed.inject(Feedback) as RecordedFeedback).said.map((toast) => toast.key),
        ).toEqual(['import.stored']);
      });

      it('asks to send the file again for a job that asked a proof, its file no longer here', async () => {
        stepUp.request.mockReset();
        reads({ status: 'step_up_required', reason: 'step_up_required' });

        await facade.follow('c1', 'customers', 'j1');

        expect(facade.error()).toBe('step_up_resend');
        expect(stepUp.request).not.toHaveBeenCalled();
      });

      it('says a job the API no longer keeps is forgotten', async () => {
        reads(new ImportRefused('not_found'));

        await facade.follow('c1', 'customers', 'j1');

        expect(facade.error()).toBe('job_forgotten');
      });

      it('offers to read again the guide and the job when neither could be read', async () => {
        api.guide.mockRejectedValue(new ImportRefused('network'));
        reads(new ImportRefused('network'));

        await Promise.all([facade.load('c1', 'customers'), facade.follow('c1', 'customers', 'j1')]);
        expect([facade.error(), facade.readFailed()]).toEqual(['network', true]);
        // The page follows it again from here, « Réessayer » pressed.
        expect(facade.jobId()).toBe('j1');

        api.guide.mockResolvedValue({ subject: 'customers' });
        reads({ report: done });
        await Promise.all([facade.load('c1', 'customers'), facade.follow('c1', 'customers', 'j1')]);
        expect(facade.report()).toEqual(done);
        expect([facade.error(), facade.readFailed()]).toEqual([null, false]);
      });

      it('offers to read the job again when it alone could not be read, at first or while it runs', async () => {
        reads(new ImportRefused({ unknown: '500' }));
        await facade.follow('c1', 'customers', 'j1');
        expect([facade.error(), facade.readFailed()]).toEqual([{ unknown: '500' }, true]);

        reads({ status: 'running' }, new ImportRefused({ unknown: '500' }));
        const following = facade.follow('c1', 'customers', 'j1');
        expect(facade.readFailed()).toBe(false);
        await vi.waitFor(() => expect(api.job).toHaveBeenCalledTimes(2));
        await following;
        expect([facade.error(), facade.readFailed()]).toEqual([{ unknown: '500' }, true]);
      });

      it('offers no reading again of an end the job was given, unless the guide is unread', async () => {
        reads({ status: 'refused', reason: 'company_closed' });
        await facade.follow('c1', 'customers', 'j1');
        expect([facade.error(), facade.readFailed()]).toEqual(['company_closed', false]);

        reads(new ImportRefused('not_found'));
        await facade.follow('c1', 'customers', 'j1');
        expect([facade.error(), facade.readFailed()]).toEqual(['job_forgotten', false]);

        api.guide.mockRejectedValue(new ImportRefused('network'));
        reads({ status: 'refused', reason: 'company_closed' });
        await Promise.all([facade.load('c1', 'customers'), facade.follow('c1', 'customers', 'j1')]);
        expect([facade.error(), facade.readFailed()]).toEqual(['company_closed', true]);
      });

      it('counts no guide unread for an answer dropped because the session moved', async () => {
        api.guide.mockRejectedValue(new SessionLeft('/api/companies/c1/import/customers'));
        await facade.reloadGuide('c1', 'customers');
        expect([facade.error(), facade.readFailed()]).toEqual([null, false]);

        // What is refused next is said with no reading again that nobody missed.
        reads({ status: 'refused', reason: 'company_closed' });
        await facade.follow('c1', 'customers', 'j1');
        expect([facade.error(), facade.readFailed()]).toEqual(['company_closed', false]);
      });

      it('leaves a job of another subject alone, and the address with it', async () => {
        reads({ report: done });

        await facade.follow('c1', 'products', 'j1');

        expect(facade.jobId()).toBeNull();
        expect(facade.report()).toBeNull();
        expect(facade.error()).toBeNull();
      });
    });
  });

  describe('« Annuler cet import »', () => {
    const undone = (removal: string | null): ImportUndone => ({
      removal,
      removed: removal === null ? [] : [{ id: 'x1', label: 'CLI-0001 Carthage' }],
      kept: [],
      rowsKept: [],
      stockTakenBack: [],
      stockKept: [],
      costsKept: [],
      updated: 0,
      changesPutBack: [],
      changesKept: [],
      changesNoted: [],
    });

    it('reads « Imports récents » again after an import is stored', async () => {
      api.run.mockResolvedValueOnce({ ...report([]), committed: true, run: 'r1', created: [2] });

      await facade.run('c1', 'customers', new File(['x'], 'f.csv'), 'create', false);

      expect(api.recent).toHaveBeenCalledWith('c1');
    });

    /** The undo is a job: the worker's end is kept under the id the API answered, and read as any job is. */
    const queued = (end: Partial<ImportJob>): void => {
      api.undo.mockResolvedValueOnce('u1');
      jobs.set('u1', ended('u1', 'customers', { kind: 'undo', ...end }));
    };

    /** What went to the bin is put back from the toast, which stands the import again. */
    it('offers « Annuler » on the toast when the undo made a delete, and the toast puts it back', async () => {
      queued({ undone: undone('rm1') });
      records.restore.mockResolvedValue(true);

      expect(await facade.undo('c1', 'r1')).toBe(true);

      expect(api.undo).toHaveBeenCalledWith('c1', 'r1');
      expect(api.job).toHaveBeenCalledWith('c1', 'u1');
      expect(effectToasts()).toEqual(['import.undo.done:annulable']);
      expect(facade.undone()?.removal).toBe('rm1');
      expect(api.recent).toHaveBeenCalledTimes(1);

      offeredNext()?.run();
      await vi.waitFor(() => expect(facade.undone()).toBeNull());
      expect(records.restore).toHaveBeenCalledWith('c1', { id: 'rm1', kind: 'import' });
      expect(api.recent).toHaveBeenCalledTimes(2);
    });

    /** An opening stock's undo makes no delete: nothing on the toast pretends to put it back. */
    it('offers no « Annuler » when nothing went to the bin, and says it is corrected by importing again', async () => {
      queued({ undone: undone(null) });

      await facade.undo('c1', 'r1');

      expect(effectToasts()).toEqual(['import.undo.done:corrigeable']);
      expect(offeredNext()).toBeNull();
    });

    it('lets go of the job of the import it took back, or a reload would show it as standing', async () => {
      api.run.mockResolvedValueOnce({ ...report([]), committed: true, run: 'r1', created: [2] });
      await facade.run('c1', 'customers', new File(['x'], 'f.csv'), 'create', false);
      expect(facade.jobId()).toBe('j1');

      queued({ undone: undone(null) });
      await facade.undo('c1', 'r1');

      expect(facade.jobId()).toBeNull();
    });

    it('says what the undo did beyond its import, once it is done', async () => {
      queued({ undone: undone(null), effects: [margin] });

      await facade.undo('c1', 'r1');

      expect(effects.say).toHaveBeenCalledExactlyOnceWith([margin]);
    });

    /** A second press waits on the job the first queued, which the API answers again: only the first says its end. */
    it('says a second press’s undo once, the first press saying it', async () => {
      api.undo.mockResolvedValue('u1');
      let finish = (): void => undefined;
      api.job.mockImplementation(
        () =>
          new Promise<ImportJob>((resolve) => {
            finish = () =>
              resolve(
                ended('u1', 'customers', {
                  kind: 'undo',
                  undone: undone(null),
                  effects: [margin],
                }),
              );
          }),
      );

      const first = facade.undo('c1', 'r1');
      const second = facade.undo('c1', 'r1');
      await vi.waitFor(() => expect(api.undo).toHaveBeenCalledTimes(2));
      await vi.waitFor(() => expect(api.job).toHaveBeenCalledTimes(1));
      finish();

      expect(await first).toBe(true);
      expect(await second).toBe(true);
      expect(api.job).toHaveBeenCalledTimes(1);
      expect(effectToasts()).toEqual(['import.undo.done:corrigeable']);
      expect(effects.say).toHaveBeenCalledTimes(1);
    });

    it('asks for the proof the API wants, then undoes', async () => {
      stepUp.request.mockReset().mockResolvedValue(true);
      api.undo.mockResolvedValueOnce('u1').mockResolvedValueOnce('u2');
      jobs.set(
        'u1',
        ended('u1', 'customers', {
          kind: 'undo',
          status: 'step_up_required',
          reason: 'step_up_required',
        }),
      );
      jobs.set('u2', ended('u2', 'customers', { kind: 'undo', undone: undone('rm1') }));

      expect(await facade.undo('c1', 'r1')).toBe(true);

      expect(stepUp.request).toHaveBeenCalledWith('step_up.intro_change');
      expect(api.undo).toHaveBeenCalledTimes(2);
      expect(facade.undone()?.removal).toBe('rm1');
    });

    it('asks for the proof the API wants before it queues the undo, then undoes', async () => {
      stepUp.request.mockReset().mockResolvedValue(true);
      api.undo.mockRejectedValueOnce(new ImportRefused('step_up_required'));
      queued({ undone: undone('rm1') });

      expect(await facade.undo('c1', 'r1')).toBe(true);

      expect(api.undo).toHaveBeenCalledTimes(2);
    });

    it('says nothing of an undo whose answer an interceptor said, or which was dropped because the session moved', async () => {
      api.undo.mockRejectedValueOnce(refusedByTheDemo(new ImportRefused('network')));
      expect(await facade.undo('c1', 'r1')).toBe(false);
      expect(api.recent).toHaveBeenCalledTimes(1);

      api.undo.mockRejectedValueOnce(
        refusedFor(new SessionLeft('/x'), new ImportRefused('network')),
      );
      expect(await facade.undo('c1', 'r1')).toBe(false);
      expect(api.recent).toHaveBeenCalledTimes(1);
      expect(failureToasts()).toEqual([]);
    });

    it('says why an undo was refused, and reads the list again', async () => {
      queued({ status: 'refused', reason: 'import_final' });
      // The time an import can be undone is the operator's (app.records.undoable_for): the refusal names it.
      TestBed.inject(TranslateService).setTranslation('fr', {
        duration: { minutes: '{{count}} minutes', hours: '{{count}} heures' },
      });
      TestBed.inject(TranslateService).use('fr');
      TestBed.inject(WebParameters).tell({
        ...WEB_PARAMETERS_UNTIL_TOLD,
        recordsUndoableSeconds: 7200,
      });

      expect(await facade.undo('c1', 'r1')).toBe(false);

      expect(failureToasts()).toEqual(['import.errors.import_final']);
      const said = (TestBed.inject(Feedback) as RecordedFeedback).said.find(
        (toast) => toast.key === 'import.errors.import_final',
      );
      expect(said?.params).toEqual({ duration: '2 heures' });
      expect(facade.undone()).toBeNull();
      expect(api.recent).toHaveBeenCalledWith('c1');
    });

    it('says the products and places an undo refused whole met', async () => {
      queued({ status: 'refused', reason: 'import_stock_stands', stands: 'P-OLD (000)' });

      expect(await facade.undo('c1', 'r1')).toBe(false);

      const said = (TestBed.inject(Feedback) as RecordedFeedback).said.find(
        (toast) => toast.key === 'import.errors.import_stock_stands',
      );
      expect(said?.params).toEqual(expect.objectContaining({ places: 'P-OLD (000)' }));
    });

    it('says an undo the worker ended on an end any job may meet in an undo’s words', async () => {
      queued({ status: 'refused', reason: 'worker_stopped' });

      expect(await facade.undo('c1', 'r1')).toBe(false);

      expect(failureToasts()).toEqual(['import.undo.ends.worker_stopped']);
    });

    it('says an undo refused before it was queued by its code', async () => {
      api.undo.mockRejectedValueOnce(new ImportRefused('import_undone'));

      expect(await facade.undo('c1', 'r1')).toBe(false);

      expect(failureToasts()).toEqual(['import.errors.import_undone']);
    });

    it('says an undo refused with an answer it has no words for by its code', async () => {
      api.undo.mockRejectedValue(new ImportRefused({ unknown: '500' }));

      expect(await facade.undo('c1', 'r1')).toBe(false);

      const said = (TestBed.inject(Feedback) as RecordedFeedback).said;
      expect(said).toEqual([
        expect.objectContaining({
          kind: 'failure',
          key: UNKNOWN_REFUSAL,
          params: expect.objectContaining({ code: '500' }),
        }),
      ]);
    });
  });
});
