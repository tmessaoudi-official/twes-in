// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { SessionLeft } from '../shared/session/session-left';
import { WatchApi } from './watch-api';
import { WatchFacade } from './watch-facade';
import { SessionData } from '../shared/session/session-data';
import { WatchSubjectGone } from './watch-types';

const NOW = Date.parse('2026-11-06T10:00:00Z');
const DAY = 24 * 60 * 60 * 1000;
/** The seconds the API says, for a span in milliseconds. */
const after = (ms: number) => ms / 1000;

describe('WatchFacade', () => {
  const api = { summary: vi.fn(), rows: vi.fn() };
  let facade: WatchFacade;

  beforeEach(() => {
    api.summary.mockReset();
    api.rows.mockReset();
    TestBed.configureTestingModule({ providers: [{ provide: WatchApi, useValue: api }] });
    facade = TestBed.inject(WatchFacade);
  });

  it('keeps the summary shown when a later read fails, and says why', async () => {
    api.summary.mockResolvedValueOnce({ count: 2, subjects: [], readAgainIn: after(DAY) });
    await facade.load('k1');
    expect(facade.summary()?.count).toBe(2);
    expect(facade.error()).toBeNull();

    api.summary.mockRejectedValueOnce(
      new HttpErrorResponse({ status: 403, error: { error: 'quota_spent' } }),
    );
    await facade.load('k1');
    expect(facade.summary()?.count).toBe(2);
    expect(facade.error()).toEqual({ unknown: 'quota_spent' });
  });

  it('holds the page of a subject once read', async () => {
    api.rows.mockResolvedValueOnce({ rows: [], total: 7 });
    await facade.loadRows('k1', 'a', 0, 25);

    expect(api.rows).toHaveBeenCalledWith('k1', 'a', 0, 25);
    expect(facade.rows()).toEqual({ status: 'ready', page: { rows: [], total: 7 } });
  });

  it('tells a subject that has gone from a read that failed', async () => {
    api.rows.mockRejectedValueOnce(new WatchSubjectGone());
    await facade.loadRows('k1', 'a', 0, 25);
    expect(facade.rows().status).toBe('gone');

    api.rows.mockRejectedValueOnce(
      new HttpErrorResponse({ status: 403, error: { error: 'quota_spent' } }),
    );
    await facade.loadRows('k1', 'a', 0, 25);
    expect(facade.rows()).toEqual({ status: 'unavailable', failure: { unknown: 'quota_spent' } });
  });

  describe('read again with time alone', () => {
    beforeEach(() => {
      vi.useFakeTimers();
      vi.setSystemTime(NOW);
    });
    afterEach(() => vi.useRealTimers());

    it('reads the summary again when it says, as a draft comes due with nothing written', async () => {
      api.summary.mockResolvedValue({ count: 0, subjects: [], readAgainIn: after(90_000) });
      await facade.load('k1');
      expect(api.summary).toHaveBeenCalledTimes(1);

      await vi.advanceTimersByTimeAsync(89_000);
      expect(api.summary).toHaveBeenCalledTimes(1);
      await vi.advanceTimersByTimeAsync(2_000);
      expect(api.summary.mock.calls).toEqual([['k1'], ['k1']]);
    });

    it('waits a day at most, and one timer whoever read the summary', async () => {
      api.summary.mockResolvedValue({ count: 0, subjects: [], readAgainIn: after(3 * DAY) });
      await facade.load('k1');
      await facade.load('k1');

      await vi.advanceTimersByTimeAsync(DAY + 1_000);
      expect(api.summary).toHaveBeenCalledTimes(3);
    });

    it('reads at once a tab shown again past the moment, which a hidden tab’s timer may have missed', async () => {
      api.summary.mockResolvedValue({ count: 0, subjects: [], readAgainIn: after(60_000) });
      await facade.load('k1');
      document.dispatchEvent(new Event('visibilitychange'));
      expect(api.summary).toHaveBeenCalledTimes(1);

      vi.setSystemTime(NOW + 120_000);
      document.dispatchEvent(new Event('visibilitychange'));
      expect(api.summary).toHaveBeenCalledTimes(2);
    });

    // One lost answer ended the timed reading for good: a quiet screen then showed the same count all day.
    it('asks again a minute after a timed reading that failed', async () => {
      api.summary.mockResolvedValueOnce({ count: 1, subjects: [], readAgainIn: 60 });
      await facade.load('k1');
      api.summary.mockRejectedValueOnce(new HttpErrorResponse({ status: 0 }));
      await vi.advanceTimersByTimeAsync(61_000);
      expect(facade.error()).toBe('network');

      api.summary.mockResolvedValue({ count: 4, subjects: [], readAgainIn: after(DAY) });
      await vi.advanceTimersByTimeAsync(61_000);
      expect(facade.summary()?.count).toBe(4);
      expect(facade.error()).toBeNull();
    });

    it('counts the readings time alone brought, which the rows on screen follow', async () => {
      api.summary.mockResolvedValue({ count: 1, subjects: [], readAgainIn: 60 });
      await facade.load('k1');
      expect(facade.renewed()).toBe(0);
      await vi.advanceTimersByTimeAsync(61_000);
      expect(facade.renewed()).toBe(1);
    });

    it('drops an answer for a company the session left while it was asked, and reads it no more', async () => {
      const session = TestBed.inject(SessionData);
      session.heard({ user: { id: 'u1' }, company: { id: 'k1' } });
      let answer: (summary: unknown) => void = () => undefined;
      api.summary.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
      const asked = facade.load('k1');

      session.heard({ user: { id: 'u1' }, company: { id: 'k2' } });
      answer({ count: 7, subjects: [], readAgainIn: 60 });
      await asked;
      await vi.advanceTimersByTimeAsync(61_000);

      expect(api.summary).toHaveBeenCalledTimes(1);
      expect(facade.summary()).toBeNull();
    });

    it('stops reading a company the session has left', async () => {
      const session = TestBed.inject(SessionData);
      session.heard({ user: { id: 'u1' }, company: { id: 'k1' } });
      api.summary.mockResolvedValue({ count: 0, subjects: [], readAgainIn: after(60_000) });
      await facade.load('k1');

      session.heard({ user: { id: 'u1' }, company: { id: 'k2' } });
      await vi.advanceTimersByTimeAsync(DAY);
      vi.setSystemTime(NOW + 2 * DAY);
      document.dispatchEvent(new Event('visibilitychange'));
      expect(api.summary).toHaveBeenCalledTimes(1);
    });
  });

  it('shows the page of rows asked last, whichever answers last', async () => {
    let late: (page: unknown) => void = () => undefined;
    api.rows.mockReturnValueOnce(new Promise((resolve) => (late = resolve)));
    const first = facade.loadRows('k1', 'a', 0, 25);
    api.rows.mockResolvedValueOnce({ rows: [], total: 9 });
    await facade.loadRows('k1', 'a', 1, 25);
    late({ rows: [], total: 1 });
    await first;
    expect(facade.rows()).toEqual({ status: 'ready', page: { rows: [], total: 9 } });
  });

  it('draws no row of the subject left, and says nothing of what it was refused', async () => {
    api.rows.mockResolvedValueOnce({ rows: [], total: 7 });
    await facade.loadRows('k1', 'a', 0, 25);
    let refuse: (error: unknown) => void = () => undefined;
    api.rows.mockReturnValueOnce(new Promise((_, reject) => (refuse = reject)));
    const left = facade.loadRows('k1', 'a', 1, 25);

    facade.enter('b');
    expect(facade.rows()).toEqual({ status: 'loading' });
    refuse(new WatchSubjectGone());
    await left;
    expect(facade.rows()).toEqual({ status: 'loading' });
  });

  it('starts over on a subject that could not be read before, and keeps the rows of one that was', async () => {
    api.rows.mockRejectedValueOnce(new WatchSubjectGone());
    await facade.loadRows('k1', 'a', 0, 25);
    facade.enter('a');
    expect(facade.rows()).toEqual({ status: 'loading' });

    api.rows.mockResolvedValueOnce({ rows: [], total: 7 });
    await facade.loadRows('k1', 'a', 0, 25);
    facade.enter('a');
    expect(facade.rows().status).toBe('ready');
  });

  it('keeps the page shown when its answer is dropped because the session moved', async () => {
    api.rows.mockResolvedValueOnce({ rows: [], total: 7 });
    await facade.loadRows('k1', 'a', 0, 25);
    api.rows.mockRejectedValueOnce(new SessionLeft('/api/companies/k1/watch/a'));
    await facade.loadRows('k1', 'a', 0, 25);
    expect(facade.rows()).toEqual({ status: 'ready', page: { rows: [], total: 7 } });
  });
});
