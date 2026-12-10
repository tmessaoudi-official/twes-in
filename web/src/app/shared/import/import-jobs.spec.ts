// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { LiveChanges } from '../realtime/live-changes';
import { ImportJobs, type ImportJobStatus } from './import-jobs';

/** A job as a reader answers it: only where it stands matters to the wait. */
interface Read {
  readonly id: string;
  readonly status: ImportJobStatus;
}

describe('ImportJobs', () => {
  const live = { on: vi.fn() };
  let jobs: ImportJobs;

  /** What a live change naming these jobs does, as the connection hands it over. */
  const liveChange = (ids: (string | null)[]): void => {
    const [kinds, handler] = live.on.mock.calls[0] as [
      string[],
      (changes: { id: string | null }[]) => void,
    ];
    expect(kinds).toEqual(['import_job']);
    handler(ids.map((id) => ({ id })));
  };

  /** A reader answering each status in turn, then the last one again. */
  const answering = (...statuses: ImportJobStatus[]) => {
    let at = 0;
    return vi.fn(async (): Promise<Read> => {
      const status = statuses[Math.min(at, statuses.length - 1)] ?? 'failed';
      at += 1;
      return { id: 'j1', status };
    });
  };

  beforeEach(() => {
    live.on.mockReset();
    TestBed.configureTestingModule({ providers: [{ provide: LiveChanges, useValue: live }] });
    jobs = TestBed.inject(ImportJobs);
  });

  afterEach(() => vi.useRealTimers());

  it('reads a job at once and answers it ended, as the first to wait on it', async () => {
    const read = answering('done');

    expect(await jobs.until('j1', read)).toEqual({
      job: { id: 'j1', status: 'done' },
      first: true,
    });
    expect(read).toHaveBeenCalledTimes(1);
  });

  it('reads again on its own after a pause that grows, telling where the job stands each time', async () => {
    vi.useFakeTimers();
    const read = answering('queued', 'running', 'running', 'done');
    const seen = vi.fn();

    const waiting = jobs.until('j1', read, { seen });
    await vi.advanceTimersByTimeAsync(0);
    expect(read).toHaveBeenCalledTimes(1);
    await vi.advanceTimersByTimeAsync(999);
    expect(read).toHaveBeenCalledTimes(1);
    await vi.advanceTimersByTimeAsync(1);
    expect(read).toHaveBeenCalledTimes(2);
    // The second pause is twice the first.
    await vi.advanceTimersByTimeAsync(1999);
    expect(read).toHaveBeenCalledTimes(2);
    await vi.advanceTimersByTimeAsync(1);
    expect(read).toHaveBeenCalledTimes(3);
    await vi.advanceTimersByTimeAsync(4000);

    expect((await waiting)?.job.status).toBe('done');
    expect(seen.mock.calls.map(([status]) => status)).toEqual([
      'queued',
      'running',
      'running',
      'done',
    ]);
  });

  it('reads a job again at once when a live change names it, and no other', async () => {
    vi.useFakeTimers();
    const read = answering('running', 'done');

    const waiting = jobs.until('j1', read);
    await vi.advanceTimersByTimeAsync(0);
    expect(read).toHaveBeenCalledTimes(1);
    liveChange(['j2', null]);
    await vi.advanceTimersByTimeAsync(0);
    expect(read).toHaveBeenCalledTimes(1);
    liveChange(['j1']);
    await vi.advanceTimersByTimeAsync(0);

    expect((await waiting)?.job.status).toBe('done');
    expect(read).toHaveBeenCalledTimes(2);
  });

  it('goes on waiting through a connection lost, and stops on any other failure', async () => {
    vi.useFakeTimers();
    const lost = new HttpErrorResponse({ status: 0 });
    const read = vi
      .fn<() => Promise<Read>>()
      .mockRejectedValueOnce(lost)
      .mockResolvedValueOnce({ id: 'j1', status: 'done' });

    const waiting = jobs.until('j1', read);
    await vi.advanceTimersByTimeAsync(1000);
    expect((await waiting)?.job.status).toBe('done');

    const refused = new HttpErrorResponse({ status: 404 });
    await expect(
      jobs.until('j2', vi.fn<() => Promise<Read>>().mockRejectedValue(refused)),
    ).rejects.toBe(refused);
  });

  it('lets go of a job no waiter wants any more, reading it no more once woken', async () => {
    vi.useFakeTimers();
    const read = answering('running');
    let wanted = true;

    const waiting = jobs.until('j1', read, { still: () => wanted });
    await vi.advanceTimersByTimeAsync(0);
    wanted = false;
    jobs.stopAsking();

    expect(await waiting).toBeNull();
    await vi.advanceTimersByTimeAsync(20_000);
    expect(read).toHaveBeenCalledTimes(1);
  });

  /** A second press is answered the same job: it waits on the first wait, and only the first says the end. */
  it('shares one wait per job, the second waiter told it is not the first', async () => {
    vi.useFakeTimers();
    const read = answering('running', 'done');
    const again = vi.fn<() => Promise<Read>>();

    const first = jobs.until('j1', read);
    await vi.advanceTimersByTimeAsync(0);
    const second = jobs.until('j1', again);
    await vi.advanceTimersByTimeAsync(1000);

    expect((await first)?.first).toBe(true);
    expect((await second)?.first).toBe(false);
    expect(read).toHaveBeenCalledTimes(2);
    expect(again).not.toHaveBeenCalled();

    // Once ended, the job is no one's wait: a later wait on it reads it afresh, as the first.
    expect((await jobs.until('j1', answering('done')))?.first).toBe(true);
  });

  it('keeps a job one waiter still wants when another has left', async () => {
    vi.useFakeTimers();
    const read = answering('running', 'done');
    let firstWanted = true;

    const first = jobs.until('j1', read, { still: () => firstWanted });
    await vi.advanceTimersByTimeAsync(0);
    const second = jobs.until('j1', read);
    firstWanted = false;
    jobs.stopAsking();
    await vi.advanceTimersByTimeAsync(0);

    expect(await first).toBeNull();
    expect((await second)?.job.status).toBe('done');
  });
});
