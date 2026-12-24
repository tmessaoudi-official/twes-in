// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { effect } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { FILTER_REFUSED } from '../errors/filter-refused';
import { refusedFor } from '../errors/said-already';
import type { FieldRefusal } from '../form/field-refusals';
import { SUBMISSION_IN_PROGRESS, SUBMISSION_UNANSWERED } from '../submissions/submission-keys';
import { demoAnswer, submissionAnswer } from '../testing/said-answers';
import { SessionData } from '../session/session-data';
import { SessionLeft } from '../session/session-left';
import { QuietReads } from './quiet-reads';
import { LatestRequest, requestState, type RequestState } from './request-state';

class Refused extends Error {
  constructor(readonly code: 'not_found' | 'held') {
    super(code);
  }
}

type Code = 'not_found' | 'network';

const codeOf = (error: unknown): Code =>
  error instanceof Refused && error.code === 'not_found' ? 'not_found' : 'network';

/** A call that answers only when told to, so a test can look at the state while it runs. */
function pending<T>(): {
  promise: Promise<T>;
  answer: (value: T) => void;
  refuse: (error: unknown) => void;
} {
  let answer!: (value: T) => void;
  let refuse!: (error: unknown) => void;
  const promise = new Promise<T>((resolve, reject) => {
    answer = resolve;
    refuse = reject;
  });
  return { promise, answer, refuse };
}

describe('requestState', () => {
  let state: RequestState<Code>;
  let quiet: QuietReads;

  beforeEach(() => {
    TestBed.resetTestingModule();
    quiet = TestBed.inject(QuietReads);
    state = TestBed.runInInjectionContext(() => requestState(codeOf));
  });

  it("forgets what a read or a save was refused for once the session leaves the company, as the facade's values are", async () => {
    const session = TestBed.inject(SessionData);
    session.heard({ user: { id: 'ann' }, company: { id: 'x' } });
    await state.write(() => Promise.reject(new Refused('held')));
    expect(state.error()).toBe('network');

    session.heard({ user: { id: 'ann' }, company: { id: 'y' } });

    expect(state.error()).toBeNull();
    expect(state.readFailed()).toBe(false);
  });

  it('says nothing of an answer dropped because the session moved, a read or a save', async () => {
    expect(await state.read(() => Promise.reject(new SessionLeft('/api/companies/x/a')))).toBe(
      false,
    );
    expect(state.error()).toBeNull();
    expect(state.readFailed()).toBe(false);
    expect(
      await state.write(() =>
        Promise.reject(refusedFor(new SessionLeft('/x'), new Refused('held'))),
      ),
    ).toBe(false);
    expect(state.error()).toBeNull();
  });

  it("runs no facade's failure for an answer dropped because the session moved, which would write into what was forgotten", async () => {
    const failed = vi.fn();
    await state.read(() => Promise.reject(new SessionLeft('/api/companies/x/a')), { failed });
    await state.write(
      () => Promise.reject(refusedFor(new SessionLeft('/x'), new Refused('held'))),
      {
        failed,
      },
    );
    expect(failed).not.toHaveBeenCalled();
    await state.read(() => Promise.reject(new Refused('not_found')), { failed });
    expect(failed).toHaveBeenCalledTimes(1);
  });

  it("leaves the error as it is for a dropped answer a facade says itself, which is the session's next company's", async () => {
    await state.read(() => Promise.reject(new Refused('not_found')));
    state.fail(new SessionLeft('/api/companies/x/a'));
    state.refuse(refusedFor(new SessionLeft('/x'), new Refused('held')));
    expect(state.error()).toBe('not_found');
  });

  it('marks a read busy while it runs, and says whether it was answered', async () => {
    const call = pending<void>();
    const reading = state.read(() => call.promise);
    expect(state.busy()).toBe(true);
    call.answer();
    expect(await reading).toBe(true);
    expect(state.busy()).toBe(false);
  });

  it('marks no read busy that nobody asked for, and leaves a mark already there as it is', async () => {
    let seen: boolean | null = null;
    await quiet.quietly(() =>
      state.read(async () => {
        seen = state.busy();
      }),
    );
    expect(seen).toBe(false);

    const write = pending<void>();
    const writing = state.write(() => write.promise);
    await quiet.quietly(() => state.read(async () => undefined));
    expect(state.busy()).toBe(true);
    write.answer();
    await writing;
    expect(state.busy()).toBe(false);
  });

  it('always marks a write, even while a quiet reload runs', async () => {
    let seen: boolean | null = null;
    await quiet.quietly(() =>
      state.write(async () => {
        seen = state.busy();
      }),
    );
    expect(seen).toBe(true);
    expect(state.busy()).toBe(false);
  });

  it('stays busy while any marked request runs, whichever ends first', async () => {
    const read = pending<void>();
    const write = pending<void>();
    const reading = state.read(() => read.promise);
    const writing = state.write(() => write.promise);
    read.answer();
    await reading;
    expect(state.busy()).toBe(true);
    write.answer();
    await writing;
    expect(state.busy()).toBe(false);

    const second = pending<void>();
    const secondWrite = state.write(() => second.promise);
    const firstRead = pending<void>();
    const secondRead = state.read(() => firstRead.promise);
    second.answer();
    await secondWrite;
    expect(state.busy()).toBe(true);
    firstRead.answer();
    await secondRead;
    expect(state.busy()).toBe(false);
  });

  it('keeps an error until the next request starts, and maps it to the screen’s code', async () => {
    expect(await state.read(() => Promise.reject(new Refused('not_found')))).toBe(false);
    expect(state.error()).toBe('not_found');
    expect(state.busy()).toBe(false);

    const next = pending<void>();
    const reading = state.read(() => next.promise);
    expect(state.error()).toBeNull();
    next.refuse(new Error('unreachable'));
    await reading;
    expect(state.error()).toBe('network');

    const write = pending<void>();
    const writing = state.write(() => write.promise);
    expect(state.error()).toBeNull();
    write.answer();
    expect(await writing).toBe(true);
    expect(state.error()).toBeNull();
  });

  it('keeps a refused write’s error through a reload nobody asked for, which clears only what a read said', async () => {
    expect(await state.write(() => Promise.reject(new Refused('not_found')))).toBe(false);
    expect(state.error()).toBe('not_found');

    // Another member's change reloads the screen: the person has not acted, so their refusal stays.
    const reload = pending<void>();
    const reloading = quiet.quietly(() => state.read(() => reload.promise));
    expect(state.error()).toBe('not_found');
    reload.answer();
    await reloading;
    expect(state.error()).toBe('not_found');
    await quiet.quietly(() => state.read(() => Promise.reject(new Error('unreachable'))));
    expect(state.error()).toBe('not_found');

    // A read the person asks for is acting.
    await state.read(async () => undefined);
    expect(state.error()).toBeNull();

    // What a read said, a reload says again or clears.
    await state.read(() => Promise.reject(new Refused('not_found')));
    await quiet.quietly(() => state.read(async () => undefined));
    expect(state.error()).toBeNull();
  });

  it('keeps what one read of a reload failed for through the reads after it, until the next reload', async () => {
    await quiet.quietly(async () => {
      await state.read(() => Promise.reject(new Error('unreachable')));
      await state.read(async () => undefined);
      await state.readAfter(async () => undefined);
    });
    expect(state.error()).toBe('network');
    expect(state.readFailed()).toBe(true);

    await quiet.quietly(async () => {
      await state.read(async () => undefined);
      await state.read(async () => undefined);
    });
    expect(state.error()).toBeNull();
    expect(state.readFailed()).toBe(false);
  });

  it('keeps a filter refused in a reload through the reads after it', async () => {
    await quiet.quietly(async () => {
      await state.read(() =>
        Promise.reject(
          new HttpErrorResponse({
            status: 422,
            error: {
              violations: [{ propertyPath: 'status', payload: { reason: FILTER_REFUSED } }],
            },
          }),
        ),
      );
      await state.read(async () => undefined);
    });
    expect(state.readFailed()).toBe(true);
  });

  it('keeps a write refused while a reload was on its way, and says a reload’s failure over a refusal gone since', async () => {
    const reload = pending<void>();
    const reloading = quiet.quietly(() => state.read(() => reload.promise));
    await state.write(() => Promise.reject(new Refused('not_found')));
    reload.refuse(new Error('unreachable'));
    await reloading;
    expect(state.error()).toBe('not_found');
    expect(state.readFailed()).toBe(false);

    // The other way round: the refusal the reload began under is gone, so its own failure is the only thing to say.
    const second = pending<void>();
    const again = quiet.quietly(() => state.read(() => second.promise));
    await state.write(async () => undefined);
    second.refuse(new Error('unreachable'));
    await again;
    expect(state.error()).toBe('network');
    expect(state.readFailed()).toBe(true);
  });

  it('keeps a write refused since a read the person asked for began, which is their latest act', async () => {
    const page = pending<void>();
    const reading = state.read(() => page.promise);
    await state.write(() => Promise.reject(new Refused('not_found')));
    page.refuse(new Error('unreachable'));
    await reading;
    expect(state.error()).toBe('not_found');
    expect(state.readFailed()).toBe(false);
  });

  it('keeps a refused write over a failure said outside a request while nobody asked, and only then', async () => {
    await state.write(() => Promise.reject(new Refused('not_found')));
    await quiet.quietly(async () => state.fail(new Error('unreachable')));
    expect(state.error()).toBe('not_found');
    expect(state.readFailed()).toBe(false);

    state.fail(new Error('unreachable'));
    expect(state.error()).toBe('network');
    expect(state.readFailed()).toBe(true);
  });

  it('ends a write at the write: the read after it is told what was answered, holds busy, and says its own failure', async () => {
    const after = pending<void>();
    const seen: string[] = [];
    const writing = state.writeAnswer(async () => 'p1', {
      reread: (answer) => {
        seen.push(answer);
        return after.promise;
      },
    });
    await Promise.resolve();
    await Promise.resolve();
    expect(seen).toEqual(['p1']);
    expect(state.busy()).toBe(true);
    after.refuse(new Refused('not_found'));
    expect(await writing).toBe('p1');
    expect(state.busy()).toBe(false);
    expect(state.error()).toBe('not_found');
    expect(state.readFailed()).toBe(true);
  });

  it('hands a form what was kept though the read after it failed, and reads nothing after a refused write', async () => {
    const reread = vi.fn(() => Promise.reject(new Error('unreachable')));
    const failed = vi.fn();
    expect(
      await state.writeOrRefuse(
        async () => 'p1',
        () => [],
        { reread },
      ),
    ).toEqual({ kept: 'p1' });
    expect(state.readFailed()).toBe(true);
    expect(await state.write(async () => undefined, { reread, failed })).toBe(true);
    expect(failed).not.toHaveBeenCalled();
    expect(reread).toHaveBeenCalledTimes(2);

    expect(await state.write(() => Promise.reject(new Refused('held')), { reread })).toBe(false);
    expect(reread).toHaveBeenCalledTimes(2);
    expect(state.readFailed()).toBe(false);
  });

  it('says nothing of the read after a write once the session moved', async () => {
    const reread = () => Promise.reject(new SessionLeft('/api/companies/x/a'));
    expect(await state.write(async () => undefined, { reread })).toBe(true);
    expect(state.error()).toBeNull();
    expect(state.readFailed()).toBe(false);
  });

  it('says whether the error shown came from a read, so a list never calls a refused save a list it could not read', async () => {
    expect(state.readFailed()).toBe(false);
    await state.read(() => Promise.reject(new Refused('not_found')));
    expect(state.readFailed()).toBe(true);

    await state.write(() => Promise.reject(new Refused('not_found')));
    expect(state.error()).toBe('not_found');
    expect(state.readFailed()).toBe(false);
    // A reload nobody asked for keeps the refusal, and with it what kind of error it is.
    await quiet.quietly(() => state.read(() => Promise.reject(new Error('unreachable'))));
    expect(state.readFailed()).toBe(false);

    state.refuse(new Refused('not_found'));
    expect(state.readFailed()).toBe(false);
    await state.writeOrRefuse(
      () => Promise.reject(new Refused('not_found')),
      () => [],
    );
    expect(state.readFailed()).toBe(false);

    await state.read(() => Promise.reject(new Refused('not_found')));
    expect(state.readFailed()).toBe(true);
    await state.read(async () => undefined);
    expect(state.readFailed()).toBe(false);
    state.fail(new Refused('not_found'));
    expect(state.readFailed()).toBe(true);
    state.clearError();
    expect(state.readFailed()).toBe(false);
  });

  it('lets an effect start a read without hanging on whether a write was refused, so a refusal is never read away', async () => {
    let reads = 0;
    TestBed.runInInjectionContext(() =>
      effect(() => {
        reads++;
        void quiet.quietly(() => state.read(async () => undefined));
      }),
    );
    TestBed.tick();
    await Promise.resolve();
    expect(reads).toBe(1);

    await state.write(() => Promise.reject(new Refused('not_found')));
    TestBed.tick();
    await Promise.resolve();

    expect(reads).toBe(1);
    expect(state.error()).toBe('not_found');
  });

  it('keeps a refusal a screen caught itself as a write’s, and says none an interceptor said', async () => {
    state.refuse(new Refused('not_found'));
    await quiet.quietly(() => state.read(async () => undefined));
    expect(state.error()).toBe('not_found');

    state.refuse(refusedFor(demoAnswer(), new Refused('not_found')));
    expect(state.error()).toBeNull();
  });

  it('drops the outcome of a read that is no longer the latest, its failure included', async () => {
    const pages = new LatestRequest();
    const shown: string[] = [];
    const failed: unknown[] = [];
    const ask = (call: Promise<string>) =>
      state.read(
        () =>
          pages.take(
            () => call,
            (answer) => shown.push(answer),
          ),
        { failed: (error) => failed.push(error) },
      );
    const answered = pending<string>();
    const refused = pending<string>();
    const reading = [ask(answered.promise), ask(refused.promise)];
    expect(await ask(Promise.resolve('latest'))).toBe(true);

    answered.answer('earlier');
    refused.refuse(new Refused('not_found'));

    expect(await Promise.all(reading)).toEqual([false, false]);
    expect(shown).toEqual(['latest']);
    expect(failed).toEqual([]);
    expect(state.error()).toBeNull();
    expect(state.readFailed()).toBe(false);
    expect(state.busy()).toBe(false);
  });

  it('says the failure of the read that is still the latest', async () => {
    const pages = new LatestRequest();
    const read = await state.read(() =>
      pages.take(
        () => Promise.reject(new Refused('not_found')),
        () => undefined,
      ),
    );
    expect(read).toBe(false);
    expect(state.error()).toBe('not_found');
    expect(state.readFailed()).toBe(true);
  });

  it('hands the failure to the facade for what it keeps beside the code', async () => {
    const seen: unknown[] = [];
    const refusal = new Refused('not_found');
    await state.read(() => Promise.reject(refusal), { failed: (error) => seen.push(error) });
    expect(
      await state.write(() => Promise.reject(refusal), { failed: (error) => seen.push(error) }),
    ).toBe(false);
    expect(seen).toEqual([refusal, refusal]);
  });

  it('lets one write say its own code, and a null code shows nothing', async () => {
    const held = new Refused('held');
    await state.write(() => Promise.reject(held), {
      code: (error) => (error instanceof Refused && error.code === 'held' ? null : codeOf(error)),
    });
    expect(state.error()).toBeNull();

    const nothing = TestBed.runInInjectionContext(() => requestState<Code>(() => null));
    await nothing.read(() => Promise.reject(new Error('refused')));
    expect(nothing.error()).toBeNull();
  });

  it.each([
    ['the demo refused', demoAnswer],
    ['a write is still being made', () => submissionAnswer(SUBMISSION_IN_PROGRESS)],
    ['a write was made and its answer lost', () => submissionAnswer(SUBMISSION_UNANSWERED)],
  ])(
    'shows no error of its own where an interceptor has said %s, read, written or failed, under a refusal or bare',
    async (_said, answer) => {
      const failed: unknown[] = [];
      for (const refusal of [refusedFor(answer(), new Refused('not_found')), answer()]) {
        state.fail(new Refused('not_found'));
        await state.read(() => Promise.reject(refusal), { failed: (error) => failed.push(error) });
        expect(state.error()).toBeNull();

        state.fail(new Refused('not_found'));
        expect(
          await state.write(() => Promise.reject(refusal), {
            failed: (error) => failed.push(error),
          }),
        ).toBe(false);
        expect(state.error()).toBeNull();
        expect(state.busy()).toBe(false);

        state.fail(new Refused('not_found'));
        await state.writeAnswer(() => Promise.reject(refusal), { code: () => 'not_found' });
        expect(state.error()).toBeNull();

        state.fail(new Refused('not_found'));
        state.fail(refusal);
        expect(state.error()).toBeNull();
      }
      // The facade's own bookkeeping still runs: only what the screen says is left out.
      expect(failed).toHaveLength(4);
    },
  );

  it('answers what a write answered, or null when it was refused', async () => {
    expect(await state.writeAnswer(() => Promise.resolve({ id: 'a1' }))).toEqual({ id: 'a1' });
    expect(await state.writeAnswer(() => Promise.reject(new Refused('not_found')))).toBeNull();
    expect(state.error()).toBe('not_found');
  });

  it('hands a dialog the fields a write refused and says nothing behind it; any other failure is the screen’s', async () => {
    const amount: FieldRefusal = {
      field: 'amount',
      reason: 'above_due',
      params: { amount: '12.000' },
    };
    const refusalsOf = (error: unknown): readonly FieldRefusal[] =>
      error instanceof Refused && error.code === 'held' ? [amount] : [];
    state.fail(new Refused('not_found'));

    expect(await state.writeOrRefuse(() => Promise.resolve('p1'), refusalsOf)).toEqual({
      kept: 'p1',
    });
    expect(
      await state.writeOrRefuse(() => Promise.reject(new Refused('held')), refusalsOf),
    ).toEqual({
      refused: [amount],
    });
    expect(state.error()).toBeNull();
    expect(state.busy()).toBe(false);

    expect(
      await state.writeOrRefuse(() => Promise.reject(new Refused('not_found')), refusalsOf),
    ).toBeNull();
    expect(state.error()).toBe('not_found');
    // A failure an interceptor already said is neither said again nor a refusal to hold the dialog on.
    expect(
      await state.writeOrRefuse(
        () => Promise.reject(refusedFor(demoAnswer(), new Refused('held'))),
        refusalsOf,
      ),
    ).toBeNull();
    expect(state.error()).toBeNull();
  });

  it('says a failure outside a request without marking busy, and forgets it on demand', () => {
    state.fail(new Refused('not_found'));
    expect(state.error()).toBe('not_found');
    expect(state.busy()).toBe(false);
    state.clearError();
    expect(state.error()).toBeNull();
  });

  it('says a read was refused for a filter, which reading again would meet, until the next request', async () => {
    const answer = new HttpErrorResponse({
      status: 422,
      error: { violations: [{ propertyPath: 'status', payload: { reason: FILTER_REFUSED } }] },
    });

    await state.read(() => Promise.reject(answer));
    expect(state.readFailed()).toBe(true);
    expect(state.readRefusedFilter()).toEqual({ asked: ['status'] });
    // The list says it in place of its rows; a page's own error line, reading `error()`, says nothing more, which a
    // facade mapping every 422 to a refused save once made « La modification a été refusée ».
    expect(state.error()).toBeNull();

    await state.read(() => Promise.resolve());
    expect(state.readFailed()).toBe(false);
    expect(state.readRefusedFilter()).toBe(false);

    await state.read(() => Promise.reject(refusedFor(answer, new Refused('not_found'))));
    expect(state.readRefusedFilter()).toEqual({ asked: ['status'] });
    expect(state.error()).toBeNull();
    state.clearError();
    expect(state.readFailed()).toBe(false);
    expect(state.readRefusedFilter()).toBe(false);

    state.fail(answer);
    expect(state.readRefusedFilter()).toEqual({ asked: ['status'] });
    expect(state.error()).toBeNull();

    await state.read(() => Promise.reject(answer));
    await state.write(() => Promise.reject(answer));
    expect(state.readFailed()).toBe(false);
    expect(state.readRefusedFilter()).toBe(false);
  });

  it('says nothing of a filter for any other failed read', async () => {
    await state.read(() => Promise.reject(new Refused('not_found')));
    expect(state.readFailed()).toBe(true);
    expect(state.readRefusedFilter()).toBe(false);
  });

  it('marks work busy and lets its failure through untouched', async () => {
    const refusal = new Refused('not_found');
    const work = pending<string>();
    const marking = state.marked(() => work.promise);
    expect(state.busy()).toBe(true);
    work.refuse(refusal);
    await expect(marking).rejects.toBe(refusal);
    expect(state.busy()).toBe(false);
    expect(state.error()).toBeNull();
    expect(await state.marked(async () => 'kept')).toBe('kept');
  });

  describe('the refusals behind the error', () => {
    const [first, second] = ['quote_answered', 'quote_delivered_whole'].map((reason) => [
      { field: '', reason, params: {} },
    ]) as [FieldRefusal[], FieldRefusal[]];

    class RefusedOn extends Refused {
      constructor(readonly refusals: readonly FieldRefusal[]) {
        super('held');
      }
    }

    it('are always those of the last failure said, whichever call it came from', async () => {
      await state.write(() => Promise.reject(new RefusedOn(first)));
      expect(state.refusals()).toEqual(first);

      await state.writeAnswer(() => Promise.reject(new RefusedOn(second)));
      expect(state.refusals()).toEqual(second);

      state.fail(new Refused('not_found'));
      expect(state.refusals()).toEqual([]);

      await state.read(() => Promise.reject(new RefusedOn(first)));
      expect(state.refusals()).toEqual(first);

      state.refuse(new RefusedOn(second));
      expect(state.refusals()).toEqual(second);
    });

    it('go once a write starts, and stay those of a refused save while a reload nobody asked for fails', async () => {
      await state.write(() => Promise.reject(new RefusedOn(first)));
      await quiet.quietly(() => state.read(() => Promise.reject(new RefusedOn(second))));
      expect(state.refusals()).toEqual(first);

      const work = pending<void>();
      const writing = state.write(() => work.promise);
      expect(state.refusals()).toEqual([]);
      work.answer(undefined);
      await writing;
    });

    it('are not kept when a form that stays open is handed them', async () => {
      await state.write(() => Promise.reject(new RefusedOn(first)));
      const answer = await state.writeOrRefuse(
        () => Promise.reject(new RefusedOn(second)),
        (error) => (error instanceof RefusedOn ? error.refusals : []),
      );

      expect(answer).toEqual({ refused: second });
      expect(state.refusals()).toEqual([]);
    });

    it('go with the company they were said in', async () => {
      const session = TestBed.inject(SessionData);
      session.heard({ user: { id: 'ann' }, company: { id: 'x' } });
      await state.write(() => Promise.reject(new RefusedOn(first)));

      session.heard({ user: { id: 'ann' }, company: { id: 'y' } });

      expect(state.refusals()).toEqual([]);
    });
  });
});
