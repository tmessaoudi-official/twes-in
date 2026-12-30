// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { AuthFacade } from '../auth/auth-facade';
import { StepUp } from '../shared/step-up/step-up';
import type { FieldValue } from '../shared/form/form-types';
import { keptAs } from '../shared/form/form-merge';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { PlatformApi, PlatformRefused } from './platform-api';
import {
  type AccountAction,
  type FailedMessagesRead,
  type ModuleDemandRow,
  type PlatformAccountRow,
  type PlatformAccountSearch,
  type PlatformCompanySearch,
  type PlatformCompanyRow,
  type PlatformDemo,
  type PlatformPasskeys,
  type PlatformCountry,
  type PlatformImports,
  type PlatformError,
  type PlatformNumber,
  type PlatformOverride,
  type PlatformPhones,
  type PlatformUnpaid,
  type UnpaidMode,
  type PlatformSettings,
  type PlatformSignup,
  type PlatformSubscriptionRow,
  type SubscriptionTerms,
  type PlatformSwitch,
  type PlatformSupport,
  type PlatformSupportRules,
} from './platform-types';
import { QuietReads } from '../shared/feedback/quiet-reads';
import { LatestRequest, requestState } from '../shared/feedback/request-state';
import { OpenSubject } from '../shared/feedback/open-subject';
import type { PhonesOutsideRanges } from '../shared/session/session';
import { sessionSignal } from '../shared/session/session-data';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/**
 * What an operator runs the platform with: who may sign up, the companies (those waiting for a decision first), and
 * accounts. All of it is the operator's, whichever company they work in: it is forgotten when their session ends.
 */
@Injectable({ providedIn: 'root' })
export class PlatformFacade {
  private readonly api = inject(PlatformApi);
  private readonly auth = inject(AuthFacade);
  private readonly stepUp = inject(StepUp);
  private readonly quietReads = inject(QuietReads);
  private readonly waitingSignal = sessionSignal<readonly PlatformCompanyRow[]>([], 'person');
  private readonly signupSignal = sessionSignal<PlatformSignup | null>(null, 'person');
  private readonly supportSignal = sessionSignal<PlatformSupport | null>(null, 'person');
  private readonly supportRulesSignal = sessionSignal<PlatformSupportRules | null>(null, 'person');
  private readonly delaysSignal = sessionSignal<readonly PlatformNumber[] | null>(null, 'person');
  private readonly demoSignal = sessionSignal<PlatformDemo | null>(null, 'person');
  private readonly importsSignal = sessionSignal<PlatformImports | null>(null, 'person');
  private readonly countrySignal = sessionSignal<PlatformCountry | null>(null, 'person');
  private readonly phonesSignal = sessionSignal<PlatformPhones | null>(null, 'person');
  private readonly unpaidSignal = sessionSignal<PlatformUnpaid | null>(null, 'person');
  private readonly showComingSignal = sessionSignal<boolean | null>(null, 'person');
  private readonly passkeysSignal = sessionSignal<PlatformPasskeys | null>(null, 'person');
  /** The version of each platform key's row when read, which a form's save sends back. */
  private versions: Readonly<Record<string, number>> = {};
  private readonly state = requestState(codeOf);
  private readonly refusedSignal = sessionSignal<PlatformRefusals>(
    { at: null, refusals: [] },
    'person',
  );
  /**
   * The fields the last write was refused on and where it was written from (`settings`, `new-company`, `owner:<id>`):
   * the page says each under its own field there, and a field typed in again forgets its own.
   */
  readonly refused = this.refusedSignal.asReadonly();

  private readonly accountsSignal = sessionSignal<readonly PlatformAccountRow[]>([], 'person');
  private readonly accountsTotalSignal = sessionSignal(0, 'person');
  private readonly demandSignal = sessionSignal<readonly ModuleDemandRow[] | null>(null, 'person');
  /** How many companies wait for each planned module, the most asked for first; null until read. */
  readonly demand = this.demandSignal.asReadonly();
  private readonly failedSignal = sessionSignal<FailedMessagesRead>(
    { total: 0, kinds: [] },
    'person',
  );
  /** What the worker gave up on, waiting to be retried on it. */
  readonly failed = this.failedSignal.asReadonly();

  /** The oldest companies waiting for a decision, a few, for the overview. */
  readonly waiting = this.waitingSignal.asReadonly();
  private readonly waitingTotalSignal = sessionSignal(0, 'person');
  /** How many companies wait for a decision in all. */
  readonly waitingTotal = this.waitingTotalSignal.asReadonly();
  private readonly everyCompanySignal = sessionSignal(0, 'person');
  /** How many companies there are, whatever their status. */
  readonly companyCount = this.everyCompanySignal.asReadonly();
  private readonly everyAccountSignal = sessionSignal(0, 'person');
  /** How many accounts there are. */
  readonly accountCount = this.everyAccountSignal.asReadonly();
  /** The page of accounts the list shows. */
  readonly accounts = this.accountsSignal.asReadonly();
  readonly accountsTotal = this.accountsTotalSignal.asReadonly();
  private readonly companiesSignal = sessionSignal<readonly PlatformCompanyRow[]>([], 'person');
  private readonly companiesTotalSignal = sessionSignal(0, 'person');
  /** The page of companies the list shows. */
  readonly companies = this.companiesSignal.asReadonly();
  readonly companiesTotal = this.companiesTotalSignal.asReadonly();
  private companySearch: PlatformCompanySearch | null = null;
  /** The company whose sheet is open. */
  private sheetId: string | null = null;
  private readonly sheetReads = new LatestRequest();
  private readonly decidedSignal = sessionSignal<PlatformCompanyRow | null>(null, 'person');
  /** The company last decided on or read alone, as the platform answered it: the page of companies may not hold it. */
  readonly decided = this.decidedSignal.asReadonly();
  private readonly goneSignal = sessionSignal<string | null>(null, 'person');
  /** The company an open sheet's address names that the platform no longer has, until another sheet is opened. */
  readonly gone = this.goneSignal.asReadonly();
  private accountSearch: PlatformAccountSearch | null = null;
  private readonly companyPages = new LatestRequest();
  private readonly accountPages = new LatestRequest();
  private readonly overviews = new LatestRequest();
  /** Null until read. */
  readonly signup = this.signupSignal.asReadonly();
  /** How companies reach the operators, null until read. */
  readonly support = this.supportSignal.asReadonly();
  readonly supportRules = this.supportRulesSignal.asReadonly();
  /** The numbers of days the platform sets, null until read. */
  readonly delays = this.delaysSignal.asReadonly();
  /** Whether visitors may try the demo and how many sandboxes may exist at once, null until read. */
  readonly demo = this.demoSignal.asReadonly();
  /** How many rows one imported file may hold, null until read. */
  readonly imports = this.importsSignal.asReadonly();
  /** The platform's own country and those it may be set to, null until read or where the API declares none. */
  readonly country = this.countrySignal.asReadonly();
  /** What becomes of a phone outside the ranges its country hands out, null until read or where the API declares none. */
  readonly phones = this.phonesSignal.asReadonly();
  /** What a company keeps once unpaid, null until read or where the API declares none. */
  readonly unpaid = this.unpaidSignal.asReadonly();
  /** Whether the installation shows what is coming until a company or a person chooses, null until read. */
  readonly showComing = this.showComingSignal.asReadonly();
  readonly passkeys = this.passkeysSignal.asReadonly();
  private readonly overridesSignal = sessionSignal<readonly PlatformOverride[]>([], 'person');
  /** Every setting the platform holds a value of its own for, empty until read. */
  readonly overrides = this.overridesSignal.asReadonly();
  private readonly subscriptionSignal = sessionSignal<PlatformSubscriptionRow | null>(
    null,
    'person',
  );
  private readonly openedSignal = sessionSignal<string | null>(null, 'person');
  /** The company whose subscription is held: an answer about another one's leaves the open panel alone. */
  private readonly subscribed = new OpenSubject(() => this.subscriptionSignal.set(null));
  /** The subscription of the company whose panel is open, null while it is being read or where there is none. */
  readonly subscription = this.subscriptionSignal.asReadonly();
  /** The company whose subscription panel is open. */
  readonly openedSubscription = this.openedSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, what a list says in place of its rows; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  readonly readRefusedFilter = this.state.readRefusedFilter;

  /**
   * What the overview shows: the switches, the companies waiting, the counts, the demand for planned modules and the
   * messages the worker gave up on.
   */
  async load(): Promise<void> {
    // A reload nobody asked for leaves busy as it is, so no action turns disabled under a pointer (QuietReads).
    await this.state.read(() =>
      this.overviews.take(
        () =>
          Promise.all([
            this.api.companies(WAITING_SEARCH),
            this.api.settings(),
            this.api.companies(COUNT_SEARCH),
            this.api.accounts(ACCOUNT_COUNT_SEARCH),
            this.api.moduleDemand(),
            this.api.failedMessages(),
          ]),
        ([waiting, settings, every, accounts, demand, failed]) => {
          this.demandSignal.set(demand);
          this.failedSignal.set(failed);
          this.waitingSignal.set(waiting.rows);
          this.waitingTotalSignal.set(waiting.total);
          this.everyCompanySignal.set(every.total);
          this.everyAccountSignal.set(accounts.total);
          this.holdSettings(settings);
        },
      ),
    );
  }

  /**
   * One page of companies. A search typed one letter at a time answers out of order, so only the answer to the last
   * question is kept.
   */
  async loadCompanies(search: PlatformCompanySearch): Promise<void> {
    this.companySearch = search;
    await this.state.read(async () => {
      const shown = await this.companyPages.take(
        () => this.api.companies(search),
        (page) => {
          this.companiesSignal.set(page.rows);
          this.companiesTotalSignal.set(page.total);
        },
      );
      return shown && this.readSheet();
    });
  }

  /** The company whose sheet the address opens, null once it is closed. Before any list is asked for, the list reads it. */
  async showCompany(companyId: string | null): Promise<void> {
    this.sheetId = companyId;
    this.goneSignal.set(null);
    if (this.companySearch !== null) await this.state.read(() => this.readSheet());
  }

  /** Reads the open sheet's company alone where the page of the list does not hold it, so it is shown and kept fresh. */
  private async readSheet(): Promise<boolean> {
    const asked = this.sheetId;
    if (asked === null || this.companiesSignal().some((row) => row.id === asked)) return true;
    return this.sheetReads.take(
      () => this.api.company(asked),
      (company) => {
        if (company === null) this.goneSignal.set(asked);
        else this.decidedSignal.set(company);
      },
    );
  }

  /** One page of accounts, each with its companies. */
  async loadAccounts(search: PlatformAccountSearch): Promise<void> {
    this.accountSearch = search;
    await this.state.read(() =>
      this.accountPages.take(
        () => this.api.accounts(search),
        (page) => {
          this.accountsSignal.set(page.rows);
          this.accountsTotalSignal.set(page.total);
        },
      ),
    );
  }

  /**
   * The subscription of the company an operator opened, null when licensing does not manage it. Only the company last
   * opened is held: the panel shows one at a time. One that could not be read closes again, or the panel would show the
   * blank terms of a company licensing does not manage.
   */
  async openSubscription(companyId: string): Promise<void> {
    this.openedSignal.set(companyId);
    this.subscriptionSignal.set(null);
    await this.state.read(
      () =>
        this.subscribed.open(
          companyId,
          () => this.api.subscription(companyId),
          (subscription) => this.subscriptionSignal.set(subscription),
        ),
      {
        failed: () => {
          if (this.openedSignal() === companyId) this.closeSubscription();
        },
      },
    );
  }

  /**
   * Reads the open panel's subscription again, quietly, after another operator changed one: the panel merges what they
   * saved into what is typed. A panel closed or moved to another company meanwhile keeps what it holds.
   */
  async readSubscriptionAgain(): Promise<void> {
    const companyId = this.openedSignal();
    if (companyId === null) return;
    try {
      await this.readHeld(companyId);
    } catch (error) {
      this.state.fail(error);
    }
  }

  /** The subscription of `companyId` as it is now, shown while its panel is the one open; false when it no longer is. */
  private readHeld(companyId: string): Promise<boolean> {
    return this.subscribed.again(
      companyId,
      () => this.api.subscription(companyId),
      (subscription) => this.subscriptionSignal.set(subscription),
    );
  }

  closeSubscription(): void {
    this.openedSignal.set(null);
    this.subscribed.close();
  }

  /**
   * True once the terms are held; the company list is read again, since its standing changed. Refused as saved since,
   * the subscription is read again, so the panel shows what is held now and the next save names its version.
   */
  async saveSubscription(
    companyId: string,
    terms: SubscriptionTerms,
    version: number,
  ): Promise<boolean> {
    this.refusedSignal.set({ at: 'subscription', refusals: [] });
    const kept = await this.state.writeAnswer(
      () => this.proven(() => this.api.setSubscription(companyId, terms, version)),
      {
        reread: (held) => {
          this.holdSubscription(companyId, held);
          return this.afterSubscription();
        },
        failed: this.refusedAt('subscription'),
      },
    );
    if (kept !== null) return true;
    if (this.state.error() !== 'record_changed') return false;
    const read = await this.rereadSubscription(companyId);
    const now = this.subscriptionSignal();
    // Sent again after its answer was lost, the save met the version its own first send moved on: what is held now
    // being what was sent, it is this save, said as saved.
    return read && now !== null && sameTerms(terms, now) ? this.savedAfterAll() : false;
  }

  /** What a subscription kept moves: the company's standing in the list, and the session when it is the open one. */
  private async afterSubscription(): Promise<void> {
    await this.refreshCompanies();
    await this.auth.refresh();
  }

  /** The subscription held now, read under a refusal, which stays said when this read fails. */
  private rereadSubscription(companyId: string): Promise<boolean> {
    return this.state.readAfter(() => this.readHeld(companyId));
  }

  /** What a write left of the subscription, shown while its company's panel is the one open. */
  private holdSubscription(companyId: string, subscription: PlatformSubscriptionRow | null): void {
    if (this.subscribed.isOpen(companyId)) this.subscriptionSignal.set(subscription);
  }

  /** A write the platform holds after all: the error is put aside and what its success reads is read. */
  private async savedAfterAll(): Promise<true> {
    this.state.clearError();
    await this.afterSubscription();
    return true;
  }

  /**
   * True once the terms are erased, on the version they were read at. Refused as changed since, the subscription is
   * read again, so the panel shows what is held now rather than terms another operator replaced.
   */
  async stopSubscription(companyId: string, version: number): Promise<boolean> {
    const stopped = await this.state.write(
      () => this.proven(() => this.api.stopSubscription(companyId, version)),
      {
        reread: () => {
          this.holdSubscription(companyId, null);
          return this.afterSubscription();
        },
      },
    );
    if (stopped || this.state.error() !== 'record_changed') return stopped;
    const read = await this.rereadSubscription(companyId);
    // No terms left is what the stop asked: one sent again after its answer was lost is this stop.
    return read && this.subscriptionSignal() === null ? this.savedAfterAll() : false;
  }

  /** The account is shown as the platform answers it, so a refused action leaves it as it was. */
  async actOnAccount(userId: string, action: AccountAction): Promise<boolean> {
    this.refusedSignal.set({ at: 'account', refusals: [] });
    return this.state.write(
      async () => {
        const updated = await this.proven(() => this.api.actOnAccount(userId, action));
        // The answer to an action does not carry the companies, which the row already holds.
        // answer-order: one row merged by its id, over whatever page is held.
        this.accountsSignal.update((rows) =>
          rows.map((row) =>
            row.id === updated.id ? { ...updated, companies: row.companies } : row,
          ),
        );
      },
      { failed: this.refusedAt('account') },
    );
  }

  /**
   * Opens a company in its country, which starts it with its preset's currency, language and zone, then invites its
   * first owner. Two writes, each said for itself: a company opened whose invitation is refused exists all the same,
   * so the outcome names it, the refusal is kept at that company's own owner field, and the lists read again after it
   * leave the refusal said. Null when the company itself was refused.
   */
  async openCompany(
    name: string,
    countryCode: string,
    ownerEmail: string,
  ): Promise<CompanyOpened | null> {
    this.refusedSignal.set({ at: 'new-company', refusals: [] });
    return this.state.marked(async () => {
      // write-steps: each write here says its own outcome; this only holds the page busy between the two.
      const companyId = await this.state.writeAnswer(
        () => this.proven(() => this.api.createCompany({ name, countryCode })),
        { failed: this.refusedAt('new-company') },
      );
      if (companyId === null) return null;
      const invited = await this.inviteOwner(companyId, ownerEmail);
      if (!invited) {
        await this.quietReads.quietly(() => this.readCompanies());
      }
      return { companyId, invited };
    });
  }

  /** An owner joins only once they accept, so the list read again shows the same owners until then. */
  async inviteOwner(companyId: string, email: string): Promise<boolean> {
    const at = `owner:${companyId}`;
    this.refusedSignal.set({ at, refusals: [] });
    return this.state.write(() => this.proven(() => this.api.inviteOwner(companyId, email)), {
      reread: () => this.readCompanies(),
      failed: this.refusedAt(at),
    });
  }

  /** The list read again drops the invitation's line from the sheet. */
  async withdrawOwnerInvitation(companyId: string, invitationId: string): Promise<boolean> {
    const at = `owner:${companyId}`;
    this.refusedSignal.set({ at, refusals: [] });
    return this.state.write(
      () => this.proven(() => this.api.withdrawOwnerInvitation(companyId, invitationId)),
      { reread: () => this.readCompanies(), failed: this.refusedAt(at) },
    );
  }

  approve(companyId: string): Promise<boolean> {
    return this.decide(() => this.api.approve(companyId));
  }

  reject(companyId: string, reason: string | null): Promise<boolean> {
    return this.decide(() => this.api.reject(companyId, reason));
  }

  /**
   * The switch shows the new value only once the platform holds it; whether it does. A refusal naming the switch, such
   * as the one moving passkeys while an account holds no other factor, is kept for the page to say under it.
   *
   * answer-order: the one switch the platform just kept, merged into the settings held.
   */
  async setSwitch(key: PlatformSwitch, value: boolean): Promise<boolean> {
    this.state.clearError();
    this.refusedSignal.set({ at: 'switch', refusals: [] });
    try {
      await this.proven(() => this.api.setSwitch(key, value));
      const signup = this.signupSignal();
      const demo = this.demoSignal();
      const passkeys = this.passkeysSignal();
      if (key === 'presentation.show-coming') {
        this.showComingSignal.set(value);
      } else if (key === 'identity.passkey_sign_in') {
        if (passkeys !== null) this.passkeysSignal.set({ ...passkeys, signInAlone: value });
      } else if (key === 'demo.enabled') {
        if (demo !== null) this.demoSignal.set({ ...demo, enabled: value });
      } else if (signup !== null) {
        this.signupSignal.set(
          key === 'signup.enabled'
            ? { ...signup, enabled: value }
            : key === 'signup.approval_required'
              ? { ...signup, approvalRequired: value }
              : key === 'approval.resuspend_updates_reason'
                ? { ...signup, resuspendUpdatesReason: value }
                : { ...signup, deletionWithdrawnWhenSoleOwner: value },
        );
      }
      return true;
    } catch (error) {
      this.refusedAt('switch')(error);
      this.state.refuse(error);
      return false;
    }
  }

  /**
   * Saves the channels changed, together or not at all, and shows what the platform then holds; the signed-in state is
   * read again with the save, since this tab's own help panel offers them.
   */
  async saveSupport(changes: Partial<PlatformSupport>): Promise<boolean> {
    const saved = await this.saveSettings(
      Object.entries(changes).map(([channel, value]) => ({ key: `support.${channel}`, value })),
    );
    if (saved) await this.auth.refresh();
    return saved;
  }

  /** Saves the delays changed, together or not at all, and shows what the platform then holds. */
  async saveDelays(changes: Readonly<Record<string, number>>): Promise<boolean> {
    return this.saveSettings(Object.entries(changes).map(([key, value]) => ({ key, value })));
  }

  /** Saves how many demo sandboxes may exist at once, with the version read, and shows what the platform then holds. */
  async saveDemoMost(most: number): Promise<boolean> {
    const key = this.demoSignal()?.most?.key;
    if (key === undefined) return false;
    return this.saveSettings([{ key, value: most }]);
  }

  /** Saves how many rows one imported file may hold, with the version read, and shows what the platform then holds. */
  async saveImportRows(rows: number): Promise<boolean> {
    const key = this.importsSignal()?.rows?.key;
    if (key === undefined) return false;
    return this.saveSettings([{ key, value: rows }]);
  }

  /** Saves the platform's country, with the version read, and shows what the platform then holds. */
  async saveCountry(country: string): Promise<boolean> {
    const key = this.countrySignal()?.key;
    if (key === undefined) return false;
    return this.saveSettings([{ key, value: country }]);
  }

  /**
   * Saves what becomes of a phone outside the ranges its country hands out, with the version read; the signed-in state
   * is read again with the save, since this tab's own phone fields read the policy from it.
   */
  async savePhones(policy: PhonesOutsideRanges): Promise<boolean> {
    const key = this.phonesSignal()?.key;
    if (key === undefined) return false;
    const saved = await this.saveSettings([{ key, value: policy }]);
    if (saved) await this.auth.refresh();
    return saved;
  }

  /** Saves what a company keeps once unpaid, with the version read, and shows what the platform then holds. */
  async saveUnpaid(mode: UnpaidMode): Promise<boolean> {
    const key = this.unpaidSignal()?.key;
    if (key === undefined) return false;
    return this.saveSettings([{ key, value: mode }]);
  }

  /**
   * Gives one setting back to its declared default, behind a recent proof, on the version read, and shows what the
   * platform then holds; the signed-in state is read again, since this tab reads some of these settings from it (the
   * phone policy, the channels). Refused as changed since, what the platform holds is read: a setting back at its
   * default already is this reset, sent again after its answer was lost; one set since stays refused.
   */
  async resetSetting(key: string): Promise<boolean> {
    this.refusedSignal.set({ at: 'reset', refusals: [] });
    let reset = await this.state.write(
      async () => {
        const version = this.versions[key];
        if (version === undefined) throw new Error(`No version was read for ${key}.`);
        return this.proven(() => this.api.resetSetting(key, version));
      },
      {
        reread: () => this.readSettings(),
        // Said under the setting's row of the list, which is where « Réinitialiser » was pressed.
        failed: this.refusedAt('reset'),
      },
    );
    if (!reset && this.state.error() === 'record_changed') {
      const read = await this.state.readAfter(() => this.readSettings());
      if (read && !this.overridesSignal().some((row) => row.key === key)) {
        this.state.clearError();
        reset = true;
      }
    }
    if (reset) await this.auth.refresh();
    return reset;
  }

  /** Puts back the value a reset gave up, on the version the reset left. */
  async putBackSetting(key: string, value: FieldValue): Promise<boolean> {
    const saved = await this.saveSettings([{ key, value }]);
    if (saved) await this.auth.refresh();
    return saved;
  }

  clearError(): void {
    this.state.clearError();
  }

  /**
   * One save of a form, each key with the version read. One saved since refuses it all as `record_changed`, and what
   * the platform holds now is read, so the form shows it and the next save names its versions.
   */
  private async saveSettings(
    changes: readonly { key: string; value: FieldValue }[],
  ): Promise<boolean> {
    this.refusedSignal.set({ at: 'settings', refusals: [] });
    const saved = await this.state.write(
      () =>
        this.proven(() =>
          this.api.saveSettings(
            changes.map(({ key, value }) => {
              const version = this.versions[key];
              if (version === undefined) throw new Error(`No version was read for ${key}.`);
              return { key, value, version };
            }),
          ),
        ),
      { reread: () => this.readSettings(), failed: this.refusedAt('settings') },
    );
    if (saved || this.state.error() !== 'record_changed') return saved;
    let same = false;
    await this.state.readAfter(async () => {
      const { values } = await this.readSettings();
      // Every key holding what was sent, the save met the versions its own first send moved on: it is this save.
      same = changes.every(({ key, value }) => keptAs(value, fieldValue(values[key])));
    });
    if (same) this.state.clearError();
    return same;
  }

  private async readSettings(): Promise<PlatformSettings> {
    const settings = await this.api.settings();
    this.holdSettings(settings);
    return settings;
  }

  private holdSettings(settings: PlatformSettings): void {
    this.signupSignal.set(settings.signup);
    this.supportSignal.set(settings.support);
    this.supportRulesSignal.set(settings.supportRules);
    this.delaysSignal.set(settings.delays);
    this.demoSignal.set(settings.demo);
    this.importsSignal.set(settings.imports);
    this.countrySignal.set(settings.country);
    this.phonesSignal.set(settings.phones);
    this.unpaidSignal.set(settings.unpaid);
    this.showComingSignal.set(settings.showComing);
    this.passkeysSignal.set(settings.passkeys);
    this.overridesSignal.set(settings.overrides);
    this.versions = settings.versions;
  }

  /**
   * Reads again everything the page shows, quietly, when a company, its owner, a grant, a subscription or a payment
   * changed elsewhere: the overview, and the lists as last searched.
   */
  async refresh(): Promise<void> {
    await Promise.all([
      this.readCompanies(),
      this.accountSearch === null ? Promise.resolve() : this.loadAccounts(this.accountSearch),
    ]);
  }

  /** Reads again what the lists last showed and the overview's counts, since a company opened or decided moves them. */
  private async readCompanies(): Promise<void> {
    await Promise.all([this.refreshCompanies(), this.load()]);
  }

  private async refreshCompanies(): Promise<void> {
    if (this.companySearch !== null) await this.loadCompanies(this.companySearch);
  }

  /**
   * Every platform write waits for the operator to prove who is at the screen again (docs/SPEC.md § 7, the step-up
   * list): asked once when the platform holds the write back, then the write is sent again. A proof holds a few
   * minutes, so the next writes in a row ask nothing.
   */
  private proven<T>(call: () => Promise<T>): Promise<T> {
    return this.stepUp.retrying(
      call,
      (error) => error instanceof PlatformRefused && error.code === 'step_up_required',
      'step_up.intro_change',
    );
  }

  /** The fields a write was refused on, kept for the place it was written from; none for any other failure. */
  private refusedAt(at: string): (error: unknown) => void {
    return (error) =>
      this.refusedSignal.set({
        at,
        refusals: error instanceof PlatformRefused ? error.refusals : [],
      });
  }

  /**
   * What the screen already knows the platform would refuse, said where it was typed as the platform's own refusal
   * would be, before any proof of who is at the screen is asked.
   */
  refuse(at: string, refusals: readonly FieldRefusal[]): void {
    this.refusedSignal.set({ at, refusals });
  }

  /** A field typed in again: its refusal no longer says what it holds. */
  forgetRefusal(field: string): void {
    this.refusedSignal.update((held) => ({
      ...held,
      refusals: held.refusals.filter((refusal) => refusal.field !== field),
    }));
  }

  /** A decided company leaves the waiting list, so the list is read again rather than edited in place. */
  private async decide(call: () => Promise<PlatformCompanyRow>): Promise<boolean> {
    this.refusedSignal.set({ at: 'decision', refusals: [] });
    const answered = async () => {
      const decided = await this.proven(call);
      // answer-order: one decision at a time, its buttons held until it is answered; it names its own company besides.
      this.decidedSignal.set(decided);
    };
    return this.state.write(answered, {
      reread: async () => {
        await this.readCompanies();
        // An operator can act on the company they are themselves working in, and its status, access and
        // subscription are read from the session by the shell.
        await this.auth.refresh();
      },
      failed: this.refusedAt('decision'),
    });
  }
}

const WAITING_SEARCH: PlatformCompanySearch = {
  page: 1,
  itemsPerPage: 3,
  q: '',
  statuses: ['pending'],
  countryCodes: [],
  order: { key: 'createdAt', direction: 'asc' },
};
const COUNT_SEARCH: PlatformCompanySearch = {
  page: 1,
  itemsPerPage: 1,
  q: '',
  statuses: [],
  countryCodes: [],
  order: null,
};
const ACCOUNT_COUNT_SEARCH: PlatformAccountSearch = {
  page: 1,
  itemsPerPage: 1,
  q: '',
  active: null,
  platformOperator: null,
  order: null,
};

/** A company the platform opened, and whether its first owner was then sent an invitation. */
export interface CompanyOpened {
  readonly companyId: string;
  readonly invited: boolean;
}

/** What a write was refused on, field by field, and the place on the page it was written from. */
export interface PlatformRefusals {
  readonly at: string | null;
  readonly refusals: readonly FieldRefusal[];
}

function codeOf(error: unknown): PlatformError | UnknownRefusal {
  return error instanceof PlatformRefused ? error.code : failureOf(error);
}

/** Whether the terms held are those sent, each as the API keeps it (a price's scale, a text's ends). */
function sameTerms(sent: SubscriptionTerms, held: SubscriptionTerms): boolean {
  return (Object.keys(sent) as (keyof SubscriptionTerms)[]).every((term) =>
    keptAs(sent[term], held[term]),
  );
}

/** A setting's value as a field holds it; anything else reads as no value. */
function fieldValue(value: unknown): FieldValue | undefined {
  return typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean'
    ? value
    : value === null
      ? null
      : undefined;
}
