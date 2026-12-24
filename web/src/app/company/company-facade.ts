// SPDX-License-Identifier: AGPL-3.0-or-later

import { LatestRequest } from '../shared/feedback/request-state';
import { computed, inject, Injectable } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { Feedback } from '../shared/feedback/feedback';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { CompanyApi, CompanyRefused } from './company-api';
import type { CompanyError, CompanyOption } from './company-types';
import { answersUnder, saidAlready, sessionLeft } from '../shared/errors/said-already';
import { nothingFoundSaid } from '../shared/submissions/found-nothing-api';
import { sessionSignal } from '../shared/session/session-data';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** How long after a support grant's end the list is read again, so the API has surely let it go. */
const AFTER_GRANT_ENDS_MS = 5_000;
/** The longest wait a browser's timer keeps: past it, `setTimeout` fires at once, and the list would be read in a loop. */
const LONGEST_TIMER_MS = 2_147_483_647;

/** Whether a company was offered for the time of a support grant which has run out. */
function grantIsOver({ supportAccessUntil }: CompanyOption): boolean {
  return supportAccessUntil !== null && Date.parse(supportAccessUntil) <= Date.now();
}

/**
 * What the switcher shows and does. Switching changes the session on the server, so the signed-in state is
 * re-read from the API afterwards rather than patched here: the session is the truth, not this signal.
 */
@Injectable({ providedIn: 'root' })
export class CompanyFacade {
  private readonly api = inject(CompanyApi);
  private readonly auth = inject(AuthFacade);
  private readonly unsaved = inject(UnsavedChanges);
  private readonly feedback = inject(Feedback);
  // The companies the person belongs to: kept across a switch, forgotten at sign-out.
  private readonly companiesSignal = sessionSignal<readonly CompanyOption[]>([], 'person');
  private readonly switchingSignal = sessionSignal(false);
  private readonly errorSignal = sessionSignal<CompanyError | UnknownRefusal | null>(null);
  private readonly readFailedSignal = sessionSignal(false, 'person');
  private readonly reads = new LatestRequest();
  private grantEnds: ReturnType<typeof setTimeout> | null = null;
  /** The sessions a switch or « Quitter » made here brought, held weakly: a session over is kept for nobody. */
  private readonly broughtHere = new WeakSet<object>();

  readonly companies = this.companiesSignal.asReadonly();
  readonly switching = this.switchingSignal.asReadonly();
  readonly error = this.errorSignal.asReadonly();
  /**
   * Whether the list itself could not be read, the companies last read being kept; `error` also says a pin or a switch
   * refused.
   */
  readonly readFailed = this.readFailedSignal.asReadonly();

  /** The company the session is working in, as the auth state last reported it. */
  readonly current = computed(() => this.auth.me()?.company ?? null);

  /**
   * True when there is somewhere else to go, or somewhere to go at all: one company open needs no switcher, but with
   * none open the only one offered is chosen there (an operator reading a company under support access, docs/SPEC.md
   * § 7).
   */
  readonly canSwitch = computed(() => {
    const offered = this.companiesSignal().length;
    return offered > 1 || (offered > 0 && this.current() === null);
  });

  /**
   * Whether the session held is the one a switch or « Quitter » of this tab brought, rather than one that moved without
   * it. `switching` is over by the time a screen hears the session change, so it cannot tell the two apart.
   */
  movedHere(): boolean {
    const held = this.auth.me();
    return held !== null && this.broughtHere.has(held);
  }

  async load(): Promise<readonly CompanyOption[]> {
    try {
      await this.reads.take(
        () => this.api.companies(),
        (companies) => {
          this.companiesSignal.set(companies);
          this.errorSignal.set(null);
          this.readFailedSignal.set(false);
          this.readAgainWhenAGrantEnds(companies);
        },
      );
      return this.companiesSignal();
    } catch (error) {
      // An answer for a session that moved is not this one's: what is shown stays, and nothing is said.
      if (sessionLeft(error)) return this.companiesSignal();
      // Kept, or a read lost in the background would take the switcher away with nothing said; but for a company whose
      // support access is over, which the read would have left out.
      // answer-order: `take` lets only the latest question's failure through.
      this.companiesSignal.update((held) => held.filter((company) => !grantIsOver(company)));
      this.readAgainWhenAGrantEnds(this.companiesSignal());
      // answer-order: as above.
      this.readFailedSignal.set(true);
      // answer-order: as above.
      this.errorSignal.set(error instanceof CompanyRefused ? error.code : failureOf(error));
      return this.companiesSignal();
    }
  }

  /**
   * Nothing is recorded when a support grant's time is up, so nothing is heard: the list is read again at that moment,
   * and the session with it when the company open was that one, so an ended grant is no longer offered.
   */
  private readAgainWhenAGrantEnds(companies: readonly CompanyOption[]): void {
    if (this.grantEnds !== null) clearTimeout(this.grantEnds);
    this.grantEnds = null;
    const ends = companies
      .map((company) =>
        company.supportAccessUntil === null ? NaN : Date.parse(company.supportAccessUntil),
      )
      .filter((end) => Number.isFinite(end));
    if (ends.length === 0) return;
    const first = Math.min(...ends);
    this.grantEnds = setTimeout(
      () => {
        this.grantEnds = null;
        if (this.auth.me() === null) return;
        const open = this.current()?.id;
        const ended = companies.some((company) => company.id === open && grantIsOver(company));
        void this.load();
        if (ended) void this.auth.refresh();
      },
      Math.min(Math.max(0, first - Date.now()) + AFTER_GRANT_ENDS_MS, LONGEST_TIMER_MS),
    );
  }

  /**
   * Pins the company every sign-in opens (null: the one last worked in), then reads the list that says so.
   *
   * answer-order: a refusal and the pin shown are the pin's own, set as it is answered; the list is read in order by
   * `load`.
   */
  async pinAtSignIn(companyId: string | null): Promise<boolean> {
    this.errorSignal.set(null);
    try {
      await this.api.pinAtSignIn(companyId);
    } catch (error) {
      // Left in no error, a failure an interceptor said in words already is not said again by the page.
      if (saidAlready(error)) return false;
      this.errorSignal.set(error instanceof CompanyRefused ? error.code : failureOf(error));
      return false;
    }
    // Shown now: the list read next may not come, and the one held would go on naming the company pinned before.
    this.companiesSignal.update((held) =>
      held.map((company) => ({ ...company, pinned: company.id === companyId })),
    );
    await this.load();
    return true;
  }

  /**
   * Returns whether the session actually moved.
   *
   * answer-order: one switch at a time, `switching` holding the menu until it ends.
   */
  async switchTo(companyId: string): Promise<boolean> {
    if (companyId === this.current()?.id) {
      return true;
    }
    // Switching rebuilds every open screen for the company chosen, so anything typed and not saved goes with it.
    if (!(await firstValueFrom(this.unsaved.confirmLeave()))) {
      return false;
    }
    this.switchingSignal.set(true);
    this.errorSignal.set(null);
    try {
      await this.api.switchTo(companyId);
      // `load` here and NOT `refresh`, deliberately: the server has already moved, so keeping the old session on
      // a failed read would show one company while acting for another. Signing out is the safe end of that.
      await this.readMoved();
      return true;
    } catch (error) {
      if (sessionLeft(error)) return false;
      // Said here, for every caller: the menu closes and the bar still names the company the session stayed in. The
      // list is read again, so a company suspended or a membership removed since it was read is no longer offered;
      // what stays in error is the switch, not that read.
      const said = saidAlready(error);
      if (!said) this.feedback.failure('company.switch_failed');
      await this.load();
      const code = error instanceof CompanyRefused ? error.code : failureOf(error);
      this.errorSignal.set(said ? null : code);
      return false;
    } finally {
      this.switchingSignal.set(false);
    }
  }

  /**
   * « Quitter »: the session leaves the company it works in, for an operator done reading one through support's access,
   * whose pages are journalled for its owner while they stay. True once left; a failure is said here, as a switch's.
   */
  async leave(): Promise<boolean> {
    if (!(await firstValueFrom(this.unsaved.confirmLeave()))) {
      return false;
    }
    this.switchingSignal.set(true);
    try {
      await this.api.leave();
      await this.readMoved();
      return true;
    } catch (error) {
      if (sessionLeft(error)) return false;
      // Left already by its own first sending, whose answer was lost: said as such where it was answered.
      if (answersUnder(error).some(nothingFoundSaid)) {
        await this.readMoved();
        return true;
      }
      if (!saidAlready(error)) this.feedback.failure('company.switch_failed');
      return false;
    } finally {
      this.switchingSignal.set(false);
    }
  }

  /** Reads the session a move made here brought, and keeps which one it is (`movedHere`). */
  private async readMoved(): Promise<void> {
    await this.auth.load();
    const held = this.auth.me();
    if (held !== null) this.broughtHere.add(held);
  }
}
