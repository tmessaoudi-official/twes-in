// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  computed,
  DestroyRef,
  DOCUMENT,
  inject,
  Injectable,
  Injector,
  signal,
} from '@angular/core';
import { type Subscription, take } from 'rxjs';
import { UNREACHABLE_STATUSES } from '../errors/unknown-refusal-api';
import { HealthApi } from '../health/health-api';
import { Session } from '../session/session';
import type { SessionEnd } from '../session/session-end';
import { Feedback } from './feedback';
import { QuietReads } from './quiet-reads';

/** A request answered sooner than this shows nothing, so a fast page never flickers. */
export const BUSY_AFTER_MS = 300;
/** A request still running after this says it is taking longer than usual. */
export const SLOW_AFTER_MS = 8_000;
/** How long to wait before each new health check while the API cannot be reached, the last one repeating. */
export const RETRY_DELAYS_S = [2, 4, 8, 16, 30] as const;

/** A 401 here may be a sign-in, a code or a passkey refused: only `NOBODY_SIGNED_IN` is a session that ended. */
const AUTH_PATHS = /^\/api\/auth\//;
/** Who is signed in, asked: nobody yet, or the session's end for whoever asked to say (`sessionEnded`). */
const WHO_IS_SIGNED_IN = '/api/auth/me';
/** What the API answers any request that asks for a session and has none. */
const NOBODY_SIGNED_IN = 'authentication_required';

/**
 * What the application is doing with the API, for the activity bar to show (docs/SPEC.md § 8 row 48): whether it
 * is working, whether that is slow, whether the API can be reached or the browser is offline, and whether the
 * session ended while the page was open. The activity interceptor reports every API request here.
 */
@Injectable({ providedIn: 'root' })
export class RequestActivity {
  private readonly health = inject(HealthApi);
  private readonly feedback = inject(Feedback);
  private readonly quietReads = inject(QuietReads);
  // Read when a refusal arrives, not at construction: the session's own requests pass through here.
  private readonly injector = inject(Injector);

  private inFlight = 0;
  private busyTimer: ReturnType<typeof setTimeout> | null = null;
  private slowTimer: ReturnType<typeof setTimeout> | null = null;
  private retryTimer: ReturnType<typeof setInterval> | null = null;
  private attempt = 0;
  private check: Subscription | null = null;
  private settledWaiters: (() => void)[] = [];
  private settleTimer: ReturnType<typeof setTimeout> | null = null;

  private readonly busySignal = signal(false);
  private readonly slowSignal = signal(false);
  private readonly retryInSignal = signal<number | null>(null);
  private readonly offlineSignal = signal(false);
  private readonly sessionExpiredSignal = signal(false);

  readonly busy = this.busySignal.asReadonly();
  readonly slow = this.slowSignal.asReadonly();
  readonly unavailable = computed(() => this.retryInSignal() !== null);
  /** Seconds before the next health check while unavailable, null while the API answers. */
  readonly retryIn = this.retryInSignal.asReadonly();
  readonly offline = this.offlineSignal.asReadonly();
  readonly sessionExpired = this.sessionExpiredSignal.asReadonly();
  private readonly sessionEndSignal = signal<SessionEnd | null>(null);
  /** What the last refused session was ended by, when the person's own act ended it. */
  readonly sessionEnd = this.sessionEndSignal.asReadonly();

  constructor() {
    const view = inject(DOCUMENT).defaultView;
    if (view !== null) {
      this.offlineSignal.set(view.navigator.onLine === false);
      const offline = () => this.offlineSignal.set(true);
      const online = () => {
        this.offlineSignal.set(false);
        if (this.unavailable()) this.retryNow();
      };
      view.addEventListener('offline', offline);
      view.addEventListener('online', online);
      inject(DestroyRef).onDestroy(() => {
        view.removeEventListener('offline', offline);
        view.removeEventListener('online', online);
        this.stopRetrying();
      });
    }
  }

  /** Whether a quiet reload is running: what it requests is not shown as activity. */
  quiet(): boolean {
    return this.quietReads.quiet();
  }

  /**
   * Runs work nobody on the screen asked for, such as reading a list again after another person changed it: its
   * requests never show the activity bar, nor mark the screen busy (`QuietReads`), while a failure to reach the
   * API is still noticed. A request the person makes meanwhile is quiet too, a moment the bar can spare.
   */
  quietly<T>(work: () => Promise<T>): Promise<T> {
    return this.quietReads.quietly(work);
  }

  /** A request began; call what it returns when it ends, however it ends. */
  started(): () => void {
    this.inFlight++;
    if (this.inFlight === 1) {
      this.busyTimer = setTimeout(() => this.busySignal.set(true), BUSY_AFTER_MS);
      this.slowTimer = setTimeout(() => this.slowSignal.set(true), SLOW_AFTER_MS);
    }
    let ended = false;
    return () => {
      if (ended) return;
      ended = true;
      this.inFlight--;
      if (this.inFlight === 0) this.idle();
    };
  }

  /**
   * Resolves once no request is in flight, looked at a turn later, so a request an answer's continuation starts (a page
   * reading itself again after a save) is waited for too. What a request did beyond its subject is said then, after the
   * page's own outcome, which would otherwise take its place on screen.
   */
  settled(): Promise<void> {
    return new Promise((resolve) => {
      this.settledWaiters.push(resolve);
      this.settleWhenIdle();
    });
  }

  /** An answer arrived from the API, so it can be reached. */
  reached(): void {
    if (this.unavailable()) this.recovered();
  }

  /**
   * A request failed with this status: the API out of reach starts the health checks, anything else proves it is
   * there. Says whether the failure was taken for the session ending, which the sign-in page then says. `code` is what
   * the API said of a refusal, null when it said none.
   */
  failed(status: number, url: string, code: string | null = null): boolean {
    // The interceptor has read the body: a 503 naming its reason reached here as `reached()`.
    if (UNREACHABLE_STATUSES.has(status)) {
      if (!this.unavailable()) {
        this.attempt = 0;
        this.waitForNextCheck();
      }
      return false;
    }
    this.reached();
    if (status !== 401 || url === WHO_IS_SIGNED_IN || !this.signedIn()) return false;
    if (AUTH_PATHS.test(url) && code !== NOBODY_SIGNED_IN) return false;
    this.sessionExpiredSignal.set(true);
    return true;
  }

  retryNow(): void {
    this.clearRetryTimer();
    this.check?.unsubscribe();
    this.check = this.health
      .status()
      .pipe(take(1))
      .subscribe((status) => {
        if (status === 'ok') {
          this.recovered();
        } else {
          this.attempt = Math.min(this.attempt + 1, RETRY_DELAYS_S.length - 1);
          this.waitForNextCheck();
        }
      });
  }

  /**
   * A refusal that arrives once nobody is signed in follows the person's own sign-out, a request that was still on its
   * way: taken for an ended session, it would say so on the sign-in page, or send the next sign-in straight back there.
   */
  private signedIn(): boolean {
    return this.injector.get(Session, null)?.me() !== null;
  }

  /**
   * A session of the person ended elsewhere (an operator, another device) and this tab's own was refused when asked
   * (`/api/auth/me`, whose 401 is otherwise nobody signed in yet): the same way out as an expiry any request notices.
   */
  sessionEnded(): void {
    if (this.signedIn()) this.sessionExpiredSignal.set(true);
  }

  /** What a 401 said ended its session, null when it merely ended: the last one heard holds. */
  heardEnd(end: SessionEnd | null): void {
    this.sessionEndSignal.set(end);
  }

  /** `SessionEnd` takes it from here: the person is sent back to sign in, or asked first. */
  acknowledgeExpiry(): void {
    this.sessionEndSignal.set(null);
    this.sessionExpiredSignal.set(false);
  }

  private waitForNextCheck(): void {
    this.clearRetryTimer();
    this.retryInSignal.set(RETRY_DELAYS_S[this.attempt]);
    this.retryTimer = setInterval(() => {
      const left = (this.retryInSignal() ?? 1) - 1;
      if (left > 0) {
        this.retryInSignal.set(left);
      } else {
        this.retryNow();
      }
    }, 1_000);
  }

  private recovered(): void {
    this.stopRetrying();
    this.feedback.success('feedback.restored');
  }

  private stopRetrying(): void {
    this.clearRetryTimer();
    this.check?.unsubscribe();
    this.check = null;
    this.attempt = 0;
    this.retryInSignal.set(null);
  }

  private clearRetryTimer(): void {
    if (this.retryTimer !== null) clearInterval(this.retryTimer);
    this.retryTimer = null;
  }

  private idle(): void {
    if (this.busyTimer !== null) clearTimeout(this.busyTimer);
    if (this.slowTimer !== null) clearTimeout(this.slowTimer);
    this.busyTimer = this.slowTimer = null;
    this.busySignal.set(false);
    this.slowSignal.set(false);
    this.settleWhenIdle();
  }

  private settleWhenIdle(): void {
    if (this.inFlight > 0 || this.settledWaiters.length === 0 || this.settleTimer !== null) return;
    this.settleTimer = setTimeout(() => {
      this.settleTimer = null;
      // A request begun meanwhile ends through idle(), which looks again.
      if (this.inFlight > 0) return;
      const waiters = this.settledWaiters;
      this.settledWaiters = [];
      for (const resolve of waiters) resolve();
    }, 0);
  }
}
