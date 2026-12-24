// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { of, Subject } from 'rxjs';
import { type ApiStatus, HealthApi } from '../health/health-api';
import { Session, type SessionState } from '../session/session';
import { Feedback } from './feedback';
import { BUSY_AFTER_MS, RequestActivity, RETRY_DELAYS_S, SLOW_AFTER_MS } from './request-activity';

describe('RequestActivity', () => {
  let health: Subject<ApiStatus>;
  let checks: number;
  const feedback = { success: vi.fn(), failure: vi.fn() };
  const me = signal<SessionState | null>(null);

  beforeEach(() => {
    vi.useFakeTimers();
    feedback.success.mockReset();
    me.set({ user: { id: 'u1' }, company: null });
    checks = 0;
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      providers: [
        { provide: Feedback, useValue: feedback },
        { provide: Session, useValue: { me: me.asReadonly() } },
        {
          provide: HealthApi,
          useValue: {
            status: () => {
              checks++;
              health = new Subject<ApiStatus>();
              return health;
            },
          },
        },
      ],
    });
  });

  afterEach(() => vi.useRealTimers());

  const activity = () => TestBed.inject(RequestActivity);

  it('is quiet exactly while a quiet reload runs, however it ends', async () => {
    let finish!: () => void;
    const running = activity().quietly(() => new Promise<void>((resolve) => (finish = resolve)));
    expect(activity().quiet()).toBe(true);
    finish();
    await running;
    expect(activity().quiet()).toBe(false);

    await activity()
      .quietly(() => Promise.reject(new Error('refused')))
      .catch(() => undefined);
    expect(activity().quiet()).toBe(false);
  });

  it('says nothing for a request that answers quickly, so a fast page never flickers', () => {
    const done = activity().started();
    vi.advanceTimersByTime(BUSY_AFTER_MS - 1);
    expect(activity().busy()).toBe(false);
    done();
    vi.advanceTimersByTime(BUSY_AFTER_MS);
    expect(activity().busy()).toBe(false);
  });

  it('shows it is working once a request has taken 300 ms, and says so again when it is slow', () => {
    const done = activity().started();
    vi.advanceTimersByTime(BUSY_AFTER_MS);
    expect(activity().busy()).toBe(true);
    expect(activity().slow()).toBe(false);

    vi.advanceTimersByTime(SLOW_AFTER_MS - BUSY_AFTER_MS);
    expect(activity().slow()).toBe(true);

    done();
    expect(activity().busy()).toBe(false);
    expect(activity().slow()).toBe(false);
  });

  it('stays busy until the last of several requests ends, and counts a finished request once', () => {
    const first = activity().started();
    const second = activity().started();
    vi.advanceTimersByTime(BUSY_AFTER_MS);
    first();
    first();
    expect(activity().busy()).toBe(true);
    second();
    expect(activity().busy()).toBe(false);
  });

  it('settles once nothing is in flight after the work an answer started, not between an answer and its follow-up', async () => {
    let settled = false;
    const receipt = activity().started();
    void activity()
      .settled()
      .then(() => (settled = true));

    // What awaited the answer reads the page again in its continuation, before the turn ends.
    let reload: () => void = () => undefined;
    receipt();
    queueMicrotask(() => (reload = activity().started()));
    await vi.advanceTimersByTimeAsync(0);
    expect(settled).toBe(false);

    reload();
    await vi.advanceTimersByTimeAsync(0);
    expect(settled).toBe(true);
  });

  it('settles on the next turn when nothing is in flight', async () => {
    let settled = false;
    void activity()
      .settled()
      .then(() => (settled = true));
    expect(settled).toBe(false);

    await vi.advanceTimersByTimeAsync(0);
    expect(settled).toBe(true);
  });

  it('turns unreachable on a network failure, retries the health check with growing waits, and says when it is back', () => {
    activity().failed(0, '/api/customers');
    expect(activity().unavailable()).toBe(true);
    expect(activity().retryIn()).toBe(RETRY_DELAYS_S[0]);

    vi.advanceTimersByTime(1000);
    expect(activity().retryIn()).toBe(RETRY_DELAYS_S[0] - 1);
    vi.advanceTimersByTime((RETRY_DELAYS_S[0] - 1) * 1000);
    expect(checks).toBe(1);
    health.next('unreachable');
    expect(activity().unavailable()).toBe(true);
    expect(activity().retryIn()).toBe(RETRY_DELAYS_S[1]);

    vi.advanceTimersByTime(RETRY_DELAYS_S[1] * 1000);
    expect(checks).toBe(2);
    health.next('ok');
    expect(activity().unavailable()).toBe(false);
    expect(activity().retryIn()).toBeNull();
    expect(feedback.success).toHaveBeenCalledWith('feedback.restored');
  });

  it('treats a gateway that answers for a down API as unreachable, and any other refusal as proof the API is there', () => {
    for (const status of [502, 503, 504]) {
      TestBed.resetTestingModule();
      TestBed.configureTestingModule({
        providers: [
          { provide: Feedback, useValue: feedback },
          { provide: Session, useValue: { me: me.asReadonly() } },
          { provide: HealthApi, useValue: { status: () => of('ok') } },
        ],
      });
      activity().failed(status, '/api/invoices');
      expect(activity().unavailable(), String(status)).toBe(true);
    }
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      providers: [
        { provide: Feedback, useValue: feedback },
        { provide: Session, useValue: { me: me.asReadonly() } },
        { provide: HealthApi, useValue: { status: () => of('ok') } },
      ],
    });
    activity().failed(422, '/api/invoices');
    activity().failed(500, '/api/invoices');
    expect(activity().unavailable()).toBe(false);
  });

  it('checks at once when asked to retry now', () => {
    activity().failed(0, '/api/customers');
    activity().retryNow();
    expect(checks).toBe(1);
    health.next('ok');
    expect(activity().unavailable()).toBe(false);
  });

  it('is back as soon as any API response arrives while it waits', () => {
    activity().failed(0, '/api/customers');
    activity().reached();
    expect(activity().unavailable()).toBe(false);
    expect(feedback.success).toHaveBeenCalledWith('feedback.restored');
    vi.advanceTimersByTime(60_000);
    expect(checks).toBe(0);
  });

  it('follows the browser going offline and online, checking again when it returns', () => {
    window.dispatchEvent(new Event('offline'));
    const tracked = activity();
    window.dispatchEvent(new Event('offline'));
    expect(tracked.offline()).toBe(true);
    window.dispatchEvent(new Event('online'));
    expect(tracked.offline()).toBe(false);
  });

  it('notices a session that ended while the page was open, but not a refused sign-in', () => {
    expect(activity().failed(401, '/api/auth/login')).toBe(false);
    expect(activity().failed(401, '/api/auth/me')).toBe(false);
    expect(activity().sessionExpired()).toBe(false);

    // Taken for the session's end, which the sign-in page says: the request's own reader says nothing more.
    expect(activity().failed(401, '/api/companies/c1/customers')).toBe(true);
    expect(activity().sessionExpired()).toBe(true);
    activity().acknowledgeExpiry();
    expect(activity().sessionExpired()).toBe(false);
  });

  // The two-step page, the connected devices and « Mon compte » ask the same address the sign-in does.
  it('takes an act of the signed-in person refused for want of a session for its end, whatever its address', () => {
    expect(activity().failed(401, '/api/auth/mfa/verify', 'invalid_code')).toBe(false);
    expect(activity().failed(401, '/api/auth/step-up', 'step_up_exhausted')).toBe(false);
    // The session read again says it through `sessionEnded`, by whoever asked whether it still stands.
    expect(activity().failed(401, '/api/auth/me', 'authentication_required')).toBe(false);
    expect(activity().sessionExpired()).toBe(false);

    expect(activity().failed(401, '/api/auth/mfa/passkeys', 'authentication_required')).toBe(true);
    expect(activity().sessionExpired()).toBe(true);
    activity().acknowledgeExpiry();

    me.set(null);
    expect(activity().failed(401, '/api/auth/mfa/passkeys', 'authentication_required')).toBe(false);
  });

  // The API said a session of the person ended, and this tab's own was refused when asked: the same way out as an
  // expiry noticed on any request, but not once the person has signed themselves out.
  it('takes a session the API says was ended for an expiry, while someone is signed in', () => {
    activity().sessionEnded();
    expect(activity().sessionExpired()).toBe(true);
    activity().acknowledgeExpiry();

    me.set(null);
    activity().sessionEnded();
    expect(activity().sessionExpired()).toBe(false);
  });

  it('keeps what ended the session for the sign-in to say, until a session merely ends or it is said', () => {
    const changed = { done: 'password_changed', finalAt: null } as const;
    activity().heardEnd(changed);
    expect(activity().sessionEnd()).toEqual(changed);
    activity().heardEnd(null);
    expect(activity().sessionEnd()).toBeNull();

    activity().heardEnd(changed);
    activity().acknowledgeExpiry();
    expect(activity().sessionEnd()).toBeNull();
  });

  it('takes a refusal that arrives once nobody is signed in for the sign-out it follows, not for a session that ended', () => {
    me.set(null);

    expect(activity().failed(401, '/api/me/notifications')).toBe(false);

    expect(activity().sessionExpired()).toBe(false);
  });
});
