// SPDX-License-Identifier: AGPL-3.0-or-later

import { onceDrawn } from '../shared/a11y/once-drawn';
import type { FieldValue } from '../shared/form/form-types';
import { toSignal } from '@angular/core/rxjs-interop';
import {
  afterNextRender,
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  ElementRef,
  effect,
  inject,
  Injector,
  linkedSignal,
  OnInit,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { MatIconModule } from '@angular/material/icon';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { type MatSlideToggleChange, MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatTabsModule } from '@angular/material/tabs';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { firstValueFrom, map } from 'rxjs';
import { LastPress } from '../shared/a11y/last-press';
import { refusalParams, refusedError, sayRefusal, worded } from '../shared/form/refusal-words';
import { TextsParts } from '../shared/i18n/texts-part';
import { SETTING_REFUSAL_TEXTS } from '../shared/settings/setting-refusals';
import { FORM_REFUSAL_TEXTS } from '../shared/form/form-refusal-texts';
import { DescriptorForm, type FieldAction } from '../shared/form/descriptor-form';
import { countriesNamed, countryName } from '../shared/i18n/country-names';
import { type PhonesOutsideRanges, Session } from '../shared/session/session';
import { EndOtherSessions } from '../account/end-other-sessions';
import { unsavedChanges } from '../shared/form/dirty-count';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import {
  buildFormGroup,
  type DescriptorFormGroup,
  type FieldError,
} from '../shared/form/form-builder';
import { keptForm } from '../shared/form/kept/kept-form';
import { fromSave } from '../shared/form/kept/saved-writes';
import { typedOver } from '../shared/form/kept/typed-over';
import { liveRecord } from '../shared/form/live-record';
import { RecordChanged } from '../shared/form/record-changed';
import type { FormDescriptor, FormValues } from '../shared/form/form-types';
import { RefusedField } from '../shared/form/refused-field';
import { typedText } from '../shared/form/typed-text';
import { typedCount } from '../shared/form/count-input';
import {
  COMPANY_NAME_MAX,
  companyNameRefusal,
  OWNER_EMAIL_MAX,
  ownerEmailRefusal,
} from './platform-rules';
import { lengthSaid } from '../shared/form/length-said';
import { Select, type SelectOption } from '../shared/form/select';
import { DataList, DataListCell } from '../shared/list/data-list';
import type { EmptyState, ListDescriptor, ListQuery } from '../shared/list/list-types';
import { CountBadge } from '../shared/ui/count-badge';
import { SelectedTabInView } from '../shared/ui/selected-tab-in-view';
import { StatusBadge } from '../shared/ui/status-badge';
import { DocumentActions } from '../shared/ui/document-actions';
import { onRecord, onRows } from '../shared/actions/record-action';
import type { ActionConfirm, ActionKind } from '../shared/actions/screen-action';
import { ScreenActions } from '../shared/actions/screen-actions';
import { companyActions, suspendQuestion, suspendVerb } from './platform-actions';
import type { StatusTone } from '../shared/theme/accent-theme';
import { RoleKeyPipe } from '../shared/i18n/role-key';
import { PlatformFacade } from './platform-facade';
import { ACCOUNTS_LIST, accountSearch, companiesListOf, companySearch } from './platform-forms';
import {
  companyStatusShown,
  PLATFORM_TABS,
  type AccountAction,
  type PlatformAccountRow,
  type PlatformCompanyRow,
  type PlatformTab,
  type PlatformSwitch,
  type PlatformNumber,
  type PlatformSubscriptionRow,
  type UnpaidMode,
} from './platform-types';
import { subscriptionForm, subscriptionTerms, subscriptionValues } from './subscription-form';
import { SUPPORT_CHANNELS, supportForm } from './support-form';

/** Whether a number typed is whole and within the bounds the platform declares. */
function numberFits(held: PlatformNumber, typed: number): boolean {
  return (
    Number.isInteger(typed) &&
    (held.min === null || typed >= held.min) &&
    (held.max === null || typed <= held.max)
  );
}

/** What a field says under it: a text key and its params. */
export interface FieldVerdict {
  readonly key: string;
  readonly params: Readonly<Record<string, unknown>>;
  /** How many characters a value past its limit holds, said beside the limit. */
  readonly count?: string;
}

/**
 * Why a typed number cannot be saved, said on its field rather than only by a greyed button: emptied, not whole, or
 * outside the bounds the platform declares; null while it is untouched or fits.
 */
function numberVerdict(
  held: PlatformNumber | null | undefined,
  typed: number | null | undefined,
): FieldVerdict | null {
  if (typed === null || typed === undefined || held === null || held === undefined) return null;
  if (Number.isNaN(typed)) return { key: 'platform.numbers.empty', params: {} };
  if (!Number.isInteger(typed)) return { key: 'import.rejections.not_a_whole_number', params: {} };
  const { min, max } = held;
  const below = min !== null && typed < min;
  const above = max !== null && typed > max;
  if (!below && !above) return null;
  if (min !== null && max !== null) {
    return { key: 'import.rejections.whole_number_between', params: { min, max } };
  }
  return below
    ? { key: 'import.rejections.at_least', params: { min } }
    : { key: 'import.rejections.at_most', params: { max } };
}

/** A confirmation covers one period at least, and at most what the API answers with the declaration. */
function periodsOf(payment: WaitingPayment): PlatformNumber {
  return {
    key: 'payments.periods',
    labelKey: 'platform.payments.periods',
    value: 1,
    min: 1,
    max: payment.periodsMax,
  };
}

/** How many of these typed texts hold something. */
function filled(texts: readonly string[]): number {
  return texts.filter((text) => typedText(text) !== '').length;
}

const LIST_PARAMS = ['q', 'status', 'country', 'state', 'sort', 'page', 'size', 'company'] as const;
const COMPANY_TONES: Readonly<Record<string, StatusTone>> = {
  pending: 'warning',
  active: 'success',
  suspended: 'neutral',
  refused: 'neutral',
  closed: 'neutral',
};

/** What the toast after each account action is said under. */
const ACCOUNT_DONE: Readonly<Record<AccountAction, string>> = {
  'end-sessions': 'ended',
  deactivate: 'deactivated',
  reactivate: 'reactivated',
  unlock: 'unlocked',
};

/** The kinds of message the screens name; another is shown by its class name, as the worker's own commands show it. */
const FAILED_KINDS: Readonly<Record<string, string>> = {
  AccountDeletionKeptToMail: 'account_deletion_kept',
  AccountDeletionToMail: 'account_deletion',
  CompanyDecisionToMail: 'company_decision',
  EmailChangeToMail: 'email_change',
  InvitationToMail: 'invitation',
  NotificationToMail: 'notification',
  PasswordResetAsked: 'password_reset',
  SecurityNoticeToMail: 'security_notice',
  SignupAsked: 'signup',
};
import { Feedback } from '../shared/feedback/feedback';
import { saidOfTheOneLeft } from '../shared/feedback/undone-elsewhere';
import { SubscriptionFacade } from '../licensing/subscription-facade';
import type { WaitingPayment } from '../licensing/subscription-types';
import { MatDialog } from '@angular/material/dialog';
import { runAction } from '../shared/actions/run-action';
import { ConfirmDialog } from '../shared/ui/confirm-dialog';
import { AmountPipe, DayPipe, MomentPipe } from '../shared/i18n/format-pipes';
import { CompanyFacade } from '../company/company-facade';
import { LiveChanges } from '../shared/realtime/live-changes';
import { PLATFORM_KINDS } from './platform-kinds';
import { refusalKey } from '../shared/errors/unknown-refusal';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { ReadFailed } from '../shared/feedback/read-failed';

/** The fields of the new company's form and the owner's invitation, under which their refusals are said. */
const FIELDS_SHOWN: ReadonlySet<string> = new Set(['name', 'email']);

/**
 * The operators' page: whether anyone may sign up, whether a company that signs up waits for approval, the
 * companies waiting for it, every company, which an operator opens and invites owners into, and accounts, whose
 * sessions an operator ends and which they deactivate or reactivate. Reached from the home page by operators only
 * (operatorGuard).
 */
@Component({
  selector: 'app-platform-page',
  imports: [
    ReadFailed,
    RefusalPipe,
    MatCardModule,
    MatIconModule,
    MatButtonModule,
    FormsModule,
    MatFormFieldModule,
    MatInputModule,
    RefusedField,
    MatSlideToggleModule,
    MatTabsModule,
    SelectedTabInView,
    RouterLink,
    TranslatePipe,
    RoleKeyPipe,
    AmountPipe,
    DayPipe,
    MomentPipe,
    DataList,
    DataListCell,
    StatusBadge,
    DocumentActions,
    CountBadge,
    Select,
    DescriptorForm,
    RecordChanged,
    NgTemplateOutlet,
  ],
  templateUrl: './platform-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PlatformPage implements OnInit {
  /** What the list says before it holds anything. */
  protected readonly accountsEmpty: EmptyState = {
    icon: 'manage_accounts',
    title: 'platform.accounts.none',
  };
  /** What the list says before it holds anything, offering the first company where the form is not open yet. */
  protected readonly companiesEmpty = computed<EmptyState>(() => ({
    icon: 'business',
    title: 'platform.companies.none',
    action: {
      id: 'create',
      label: 'platform.companies.new',
      icon: 'add',
      run: () => this.showForm(true),
      shown: !this.creating(),
    },
  }));
  private readonly platform = inject(PlatformFacade);
  private readonly payments = inject(SubscriptionFacade);
  private readonly dialog = inject(MatDialog);
  private readonly feedback = inject(Feedback);
  private readonly destroyRef = inject(DestroyRef);
  private readonly route = inject(ActivatedRoute);
  private readonly translate = inject(TranslateService);
  private readonly session = inject(Session);
  private readonly endOtherSessions = inject(EndOtherSessions);
  private readonly texts = inject(TextsParts);
  private readonly workingCompanies = inject(CompanyFacade);
  private readonly unsaved = inject(UnsavedChanges);
  private readonly router = inject(Router);

  /**
   * « Accès du support »: every company whose owner lets support read it now, which an operator in no company opens
   * from here as from the switcher (docs/SPEC.md § 7, support access as a bug).
   */
  protected readonly grants = computed(() =>
    this.workingCompanies.companies().filter((company) => company.supportAccessUntil !== null),
  );

  protected readonly tabs = PLATFORM_TABS;
  /** The tab the address names, the overview where it names none. */
  protected readonly tab = toSignal(
    this.route.queryParamMap.pipe(
      map(
        (params): PlatformTab =>
          PLATFORM_TABS.find((known) => known === params.get('tab')) ?? 'overview',
      ),
    ),
    { initialValue: 'overview' as PlatformTab },
  );
  /** The company whose sheet is open, named by the address. */
  private readonly openedId = toSignal(
    this.route.queryParamMap.pipe(map((params) => params.get('company'))),
    { initialValue: null },
  );
  /**
   * The row of that company: found in the page shown, and kept when a search moves the page on while the sheet is
   * open, so reading a sheet does not lose it to the list behind. A decision taken here is shown as the platform
   * answered it: a list of the waiting companies no longer holds the one just approved.
   */
  protected readonly opened = linkedSignal<
    {
      id: string | null;
      rows: readonly PlatformCompanyRow[];
      decided: PlatformCompanyRow | null;
    },
    PlatformCompanyRow | null
  >({
    source: () => ({
      id: this.openedId(),
      rows: this.platform.companies(),
      decided: this.platform.decided(),
    }),
    computation: ({ id, rows, decided }, previous) => {
      if (id === null) return null;
      const known = [
        // Just answered, it is newer than the list, which may no longer hold the company once it is read again.
        previous !== undefined && previous.source.decided !== decided ? decided : null,
        ...rows,
        previous?.value ?? null,
        // A company read alone, which the page of the list does not hold.
        decided,
      ];
      return known.find((row) => row?.id === id) ?? null;
    },
  });
  /** A company's actions, declared once for its row, its waiting card and its sheet. */
  private readonly companyRecordActions = companyActions({
    approve: (company) => void this.approve(company),
    suspend: (company) => void this.suspend(company),
    reasonChangeable: () => this.platform.signup()?.resuspendUpdatesReason === true,
    busy: () => this.busy(),
  });
  /** The countries the platform's country setting offers, the fiscal presets', by content: a save reads the same. */
  private readonly presetCountries = computed(() => this.platform.country()?.choices ?? [], {
    equal: (a, b) => a.join() === b.join(),
  });
  private readonly screenLanguage = toSignal(this.translate.onLangChange, { initialValue: null });
  /** The companies list, its country filter offering the countries the platform's country setting offers. */
  protected readonly companiesList = computed<ListDescriptor<PlatformCompanyRow>>(() => ({
    ...companiesListOf(this.presetCountries(), this.screen()),
    actions: onRows(this.companyRecordActions),
  }));
  /** The open sheet's actions: its bar draws them, and the keys, Ctrl K and the « ? » sheet offer them. */
  protected readonly sheetActions = computed(() =>
    onRecord(this.companyRecordActions, this.opened(), this.busy()),
  );
  /** Each waiting company with its actions, built once per change rather than on every check of the template. */
  protected readonly waitingCards = computed(() =>
    this.platform.waiting().map((company) => ({
      company,
      actions: onRecord(this.companyRecordActions, company, this.busy()),
    })),
  );
  /**
   * An account's actions, declared on its list as a member's are on the company's (one canon of actions): reactivating
   * is a button, what ends access sits behind « ⋮ » and asks first, naming the person.
   */
  private readonly ownId = computed(() => this.session.me()?.user.id ?? null);
  protected readonly accountsList = computed<ListDescriptor<PlatformAccountRow>>(() => ({
    ...ACCOUNTS_LIST,
    actions: [
      {
        id: 'reactivate',
        label: 'platform.accounts.reactivate',
        icon: 'lock_open',
        shown: (row) => !row.active,
        disabled: () => this.busy(),
        run: (row) => void this.act(row, 'reactivate'),
      },
      {
        // An owner's lock is the platform's to lift; a member's is their owner's, from the company's members.
        id: 'unlock',
        label: 'platform.accounts.unlock',
        icon: 'lock_open',
        rare: true,
        shown: (row) =>
          row.passwordLockedUntil !== null &&
          row.companies.some((membership) => membership.role === 'owner'),
        disabled: () => this.busy(),
        run: (row) => void this.act(row, 'unlock'),
      },
      {
        // One's own account: every session but this tab, as « Mon compte » ends them, since ending this one too keeps
        // nobody out that a new password does not.
        id: 'end-other-sessions',
        label: 'platform.accounts.end_other_sessions',
        icon: 'logout',
        shown: (row) => row.id === this.ownId(),
        disabled: () => this.busy(),
        run: () => void this.endOtherSessions.run(),
      },
      {
        // Nothing brings a session back: whoever was signed in signs in again.
        id: 'end-sessions',
        label: 'platform.accounts.end_sessions',
        icon: 'logout',
        destructive: true,
        shown: (row) => row.active && row.id !== this.ownId(),
        disabled: () => this.busy(),
        run: (row) => void this.act(row, 'end-sessions'),
        confirm: (row) => ({
          kind: 'definitif',
          title: 'platform.accounts.end_sessions_title',
          message: 'platform.accounts.end_sessions_message',
          messageParams: { name: row.displayName },
          confirmLabel: 'platform.accounts.end_sessions',
          keepLabel: 'platform.accounts.keep',
        }),
      },
      {
        // « Réactiver » gives the account back, so this is corrected rather than final.
        id: 'deactivate',
        label: 'platform.accounts.deactivate',
        icon: 'block',
        rare: true,
        // The API refuses one's own (`own_account`): it is never offered.
        shown: (row) => row.active && row.id !== this.ownId(),
        disabled: () => this.busy(),
        run: (row) => void this.act(row, 'deactivate'),
        confirm: (row) => ({
          kind: 'corrigeable',
          title: 'platform.accounts.deactivate_title',
          message: 'platform.accounts.deactivate_message',
          messageParams: { name: row.displayName },
          confirmLabel: 'platform.accounts.deactivate',
          keepLabel: 'platform.accounts.keep',
        }),
      },
    ],
  }));
  protected readonly companiesTotal = this.platform.companiesTotal;
  protected readonly accountsTotal = this.platform.accountsTotal;
  protected readonly companyCount = this.platform.companyCount;
  protected readonly accountCount = this.platform.accountCount;
  protected readonly waitingTotal = this.platform.waitingTotal;
  /** Whether the form that opens a company is shown. */
  protected readonly creating = signal(false);
  protected readonly companyRowId = (row: PlatformCompanyRow): string => `company-${row.name}`;
  protected readonly accountRowId = (row: { email: string }): string => `account-${row.email}`;

  protected readonly waitingPayments = this.payments.waiting;
  /** The queue's own failed read: a refused decision is said as it is refused, by a toast. */
  protected readonly paymentsUnread = this.payments.readFailed;
  protected readonly paymentsError = this.payments.error;
  /** A payment's decision on its way: a second press would be told as refused what the first one did. */
  protected readonly paymentsBusy = computed(() => this.busy() || this.payments.busy());
  /** « Aucun … » is said of what was read, never of a read still on its way or that failed. */
  protected readonly noPayments = computed(
    () => this.payments.waitingRead() && !this.payments.readFailed(),
  );
  protected readonly noneWaiting = computed(
    () => this.platform.signup() !== null && !this.platform.readFailed(),
  );
  protected readonly grantsUnread = this.workingCompanies.readFailed;
  /** Why, when the API answered; its own codes say no more than the line does. */
  protected readonly grantsFailure = computed(() => {
    const failure = this.workingCompanies.error();
    return failure === null || typeof failure === 'string' ? null : failure;
  });
  /** « Me prévenir » (row 150): the planned modules at least one company waits for, the most asked for first. */
  protected readonly awaited = computed(() =>
    (this.platform.demand() ?? []).filter((row) => row.companies > 0),
  );
  protected readonly noneAwaited = computed(
    () => this.platform.demand() !== null && this.awaited().length === 0,
  );
  /** How many periods each waiting payment is taken to cover, by declaration; one unless the operator says otherwise. */
  protected readonly periodsFor = signal<Readonly<Record<string, number>>>({});
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly injector = inject(Injector);
  private readonly lastPress = inject(LastPress);
  private readonly companyForm = viewChild('companyForm', { read: ElementRef<HTMLElement> });

  protected readonly waiting = this.platform.waiting;
  protected readonly failed = this.platform.failed;
  /** The translation key naming a kind of failed message, null for one the screens do not know yet. */
  protected readonly failedKind = (kind: string): string | null =>
    kind in FAILED_KINDS ? `platform.failed.kinds.${FAILED_KINDS[kind]}` : null;
  protected readonly signup = this.platform.signup;

  /**
   * How a company reaches the operators, as the settings' own form: each channel's field refuses what the API would and
   * in its words, once left and then at every key (docs/SPEC.md § 7, 2026-10-27 20:57).
   */
  private readonly supportRules = computed(() => this.platform.supportRules(), {
    equal: (a, b) => JSON.stringify(a) === JSON.stringify(b),
  });
  protected readonly supportDescriptor = computed<FormDescriptor>(() =>
    supportForm(this.supportRules()),
  );
  /** What the platform holds, by content: a reload answering the same values keeps what is typed. */
  private readonly supportSaved = computed<FormValues | null>(
    () => {
      const saved = this.platform.support();
      return saved === null ? null : { ...saved };
    },
    { equal: (a, b) => JSON.stringify(a) === JSON.stringify(b) },
  );
  /** One form once the channels are read: new rules and another operator's save come into it. */
  protected readonly supportGroup = keptForm({
    id: () => (this.supportSaved() === null ? null : 'support'),
    descriptor: this.supportDescriptor,
    values: () => this.supportSaved(),
  });
  /**
   * Another operator's save of the channels comes into the form as it does into every editor: what nobody typed here
   * is taken, what was typed stays, and a channel both changed is offered both ways. A platform setting is saved under
   * its own row, so any of them may be one the form shows; settings that did not move change nothing.
   */
  protected readonly supportSync = liveRecord({
    kind: 'platform_setting',
    id: () => null,
    matches: () => true,
    form: this.supportGroup,
    reload: () => this.platform.refresh(),
    saved: () => this.supportSaved(),
  });
  private readonly supportForm = viewChild<DescriptorForm>('supportForm');
  private readonly subscriptionForm = viewChild<DescriptorForm>('subscriptionForm');
  /**
   * The platform's country: the support's numbers are read by it whatever company the operator has open, and a new
   * company starts on it.
   */
  protected readonly platformPhoneCountry = computed(() => this.platform.country()?.value ?? '');
  /**
   * WhatsApp follows the phone while it is the same number: a phone typed anew moves it too, until a WhatsApp number of
   * its own is typed, which then stays. Read from the form, so following needs nothing stored beside the two numbers.
   * A phone that comes with a saved version moves nothing: that version says both numbers.
   */
  private readonly whatsappFollowsPhone = effect((onCleanup) => {
    const group = this.supportGroup();
    const phone = group?.controls['phone'];
    const whatsapp = group?.controls['whatsapp'];
    if (phone === undefined || whatsapp === undefined) return;
    let before = typedText(String(phone.value ?? ''));
    const typing = phone.valueChanges.subscribe((value) => {
      if (!fromSave() && typedText(String(whatsapp.value ?? '')) === before) {
        whatsapp.setValue(value);
        whatsapp.markAsDirty();
      }
      before = typedText(String(value ?? ''));
    });
    onCleanup(() => typing.unsubscribe());
  });
  /** One press puts the phone's number in WhatsApp again, after it was typed apart; the field stays the operator's. */
  protected readonly supportActions: Readonly<Record<string, FieldAction>> = {
    whatsapp: {
      label: 'platform.support.same_as_phone',
      disabled: () => typedText(String(this.supportGroup()?.controls['phone']?.value ?? '')) === '',
      run: () => {
        const group = this.supportGroup();
        const whatsapp = group?.controls['whatsapp'];
        if (group === null || whatsapp === undefined) return;
        whatsapp.setValue(group.controls['phone']?.value ?? '');
        whatsapp.markAsDirty();
        whatsapp.markAsTouched();
      },
    },
  };
  private readonly supportTyped = unsavedChanges(this.supportGroup, this.supportSaved);
  protected readonly supportChanged = computed(() => this.supportTyped() > 0);
  protected readonly delays = this.platform.delays;
  /** Every setting the operator changed, each of which « Réinitialiser » gives back to its declared default. */
  protected readonly overrides = this.platform.overrides;
  /** Every number the cards show, each saved under its own key. */
  private readonly numbers = computed<readonly PlatformNumber[]>(() =>
    [
      ...(this.platform.delays() ?? []),
      this.platform.demo()?.most ?? null,
      this.platform.imports()?.rows ?? null,
    ].filter((number) => number !== null),
  );
  /**
   * What is typed or chosen in the cards, by key, until saved: the very text of a number, so one emptied or not yet
   * whole stays in its box as typed. One another operator saves meanwhile shows theirs, and the screen says so.
   */
  private readonly settingsTyped = typedOver<string>(() => {
    const country = this.platform.country();
    const phones = this.platform.phones();
    const unpaid = this.platform.unpaid();
    return {
      ...Object.fromEntries(this.numbers().map((held) => [held.key, String(held.value)])),
      ...(country === null ? {} : { [country.key]: country.value }),
      ...(phones === null ? {} : { [phones.key]: phones.value }),
      ...(unpaid === null ? {} : { [unpaid.key]: unpaid.value }),
    };
  }, 'platform.typed_replaced');
  /** What a card's field shows: what is typed in it, else what the platform holds. */
  protected typedOr(key: string, held: string | number): string {
    return this.settingsTyped.typed()[key] ?? String(held);
  }
  /** The number typed over a held one, null while nothing else than what is held is typed. */
  private numberTyped(held: PlatformNumber | null | undefined): number | null {
    const text = held ? this.settingsTyped.typed()[held.key] : undefined;
    const count = text === undefined ? null : typedCount(text);
    return count === held?.value ? null : count;
  }
  /** What is chosen over a held value, null while nothing else than what is held is chosen. */
  private picked(held: { readonly key: string; readonly value: string } | null): string | null {
    const picked = held === null ? undefined : this.settingsTyped.typed()[held.key];
    return picked === undefined || picked === held?.value ? null : picked;
  }
  /** What differs from the platform, or null while a typed value is not a whole number within its bounds. */
  private readonly delayChanges = computed<Record<string, number> | null>(() => {
    const changes: Record<string, number> = {};
    for (const delay of this.platform.delays() ?? []) {
      const typed = this.numberTyped(delay);
      if (typed === null) continue;
      if (!numberFits(delay, typed)) return null;
      changes[delay.key] = typed;
    }
    return changes;
  });
  protected readonly delaysReady = computed(() => {
    const changes = this.delayChanges();
    return changes !== null && Object.keys(changes).length > 0;
  });
  protected readonly demo = this.platform.demo;
  protected readonly showComing = this.platform.showComing;
  protected readonly passkeys = this.platform.passkeys;
  /** A typed count differing from the platform's, whole and within its bounds. */
  protected readonly demoMostReady = computed(() =>
    this.numberReady(this.platform.demo()?.most ?? null),
  );
  protected readonly imports = this.platform.imports;
  protected readonly importRowsReady = computed(() =>
    this.numberReady(this.platform.imports()?.rows ?? null),
  );
  private numberReady(held: PlatformNumber | null): boolean {
    const typed = this.numberTyped(held);
    return held !== null && typed !== null && numberFits(held, typed);
  }
  protected readonly country = this.platform.country;
  /** A country picked that differs from the platform's. */
  protected readonly countryReady = computed(() => this.picked(this.platform.country()) !== null);
  /** The countries the platform may be set to, the presets' own, each as every screen names a country. */
  protected readonly countryChoices = computed<SelectOption[]>(() =>
    countriesNamed(this.presetCountries(), this.screen()).map(({ code, label }) => ({
      value: code,
      label,
      testId: `platform-country-select-${code}`,
    })),
  );
  protected readonly phones = this.platform.phones;
  /** A policy picked that differs from the platform's. */
  protected readonly phonesReady = computed(() => this.picked(this.platform.phones()) !== null);
  /** The two policies the ruling names, refusing first, as the API declares them. */
  protected readonly phonesChoices: readonly SelectOption[] = (['refuse', 'keep'] as const).map(
    (policy) => ({
      value: policy,
      label: `platform.phones.${policy}`,
      testId: `platform-phones-select-${policy}`,
    }),
  );
  protected readonly unpaid = this.platform.unpaid;
  /** A mode picked that differs from the platform's. */
  protected readonly unpaidReady = computed(() => this.picked(this.platform.unpaid()) !== null);
  /** Named as a company's own subscription names them. */
  protected readonly unpaidChoices: readonly SelectOption[] = (
    ['read_only', 'locked'] as const
  ).map((mode) => ({
    value: mode,
    label: `platform.subscription.modes.${mode}`,
    testId: `platform-unpaid-select-${mode}`,
  }));
  protected readonly busy = this.platform.busy;
  protected readonly error = this.platform.error;
  /**
   * What the page's line says: a conflict in its reason's words, since no field shows the state of what was acted on
   * (a company its owner closed meanwhile, one that already has an owner, an account that owns none), else the code's.
   * It reads the platform's refusals itself rather than through RefusalLine, which would also turn the line of a save
   * refused on fields into the first field's words, where it now asks to correct what is marked.
   */
  protected readonly errorSaid = computed((): FieldError | null => {
    const code = this.error();
    if (code !== 'conflict') return code === null ? null : refusalKey('platform.errors', code);
    const [refusal] = this.platform.refused().refusals;
    if (refusal === undefined) return { key: 'platform.errors.refused', params: {} };
    // A name or an address another record holds is said under its field, as a value refused is.
    return FIELDS_SHOWN.has(refusal.field)
      ? refusalKey('platform.errors', 'invalid')
      : refusedError(this.translate, refusal);
  });
  protected readonly accounts = this.platform.accounts;
  protected readonly companies = this.platform.companies;
  protected readonly lengthSaid = lengthSaid;
  protected readonly companyNameMax = COMPANY_NAME_MAX;
  protected readonly ownerEmailMax = OWNER_EMAIL_MAX;
  protected readonly companyName = signal('');
  /**
   * A new company's country, which starts on the platform's own until another is picked. Its source is a `computed`,
   * which notifies only when the country itself changes: every settings read hands a new object holding the same one,
   * and a `linkedSignal` reading that object put the operator's pick back to the platform's on each read.
   */
  protected readonly companyCountry = linkedSignal(() => this.platformPhoneCountry());
  protected readonly ownerEmail = signal('');
  /** What is typed in each company's owner field, by company. */
  protected readonly ownerEmails = signal<Readonly<Record<string, string>>>({});
  protected readonly subscription = this.platform.subscription;
  protected readonly openedSubscription = this.platform.openedSubscription;
  /** The countries a company may be opened in: those the platform's country setting offers, the fiscal presets'. */
  protected readonly countryOptions = computed<SelectOption[]>(() =>
    countriesNamed(this.presetCountries(), this.screen()).map(({ code, label }) => ({
      value: code,
      label,
      testId: `platform-company-country-option-${code}`,
    })),
  );
  /** The screen's language, read again when it changes; the device's before the texts have arrived. */
  private screen(): string {
    this.screenLanguage();
    return this.translate.getCurrentLang() ?? this.translate.getFallbackLang() ?? '';
  }
  /** A company's country as every screen names one: its flag and the browser's name in the screen's language. */
  protected countryNamed(code: string): string {
    return countryName(code, this.screen());
  }
  protected readonly subscriptionDescriptor = subscriptionForm();
  /** The terms in the open panel, which start from what the company holds, or a month where it holds none. */
  protected readonly subscriptionGroup = signal<DescriptorFormGroup>(
    // The panel left open by an earlier visit shows its company's terms.
    buildFormGroup(this.subscriptionDescriptor, subscriptionValues(this.platform.subscription())),
  );
  /** The terms the company holds, against which what was typed is told apart from what was not. */
  private readonly heldTerms = computed(() => subscriptionValues(this.subscription()));
  /**
   * Another operator's save comes into the open panel as it does into every editor: what nobody typed here is taken,
   * what was typed stays, and a term both changed is offered both ways. The platform's channel names no record, so
   * any subscription change reads the open one again, and terms that did not move change nothing.
   */
  protected readonly subscriptionSync = liveRecord({
    kind: 'subscription',
    id: () => this.openedSubscription(),
    matches: () => this.openedSubscription() !== null,
    form: () => (this.openedSubscription() === null ? null : this.subscriptionGroup()),
    reload: () => this.platform.readSubscriptionAgain(),
    saved: () => (this.openedSubscription() === null ? null : this.heldTerms()),
    version: () => this.subscription()?.version ?? 0,
  });
  /** How many terms typed in the open panel are not saved, against what the panel last read. */
  private readonly termsTyped = unsavedChanges(
    computed(() => (this.openedSubscription() === null ? null : this.subscriptionGroup())),
    this.heldTerms,
  );
  /**
   * What is typed in the cards and not saved: each card saves on its own, beside its fields, but leaving the page or
   * reloading it loses all of them alike, so the page is held while any holds something.
   */
  private readonly cardChanges = computed(() => {
    // One unsaved change for each number typed otherwise than held, one emptied or out of bounds included.
    return (
      this.numbers().filter((held) => this.numberTyped(held) !== null).length +
      (this.countryReady() ? 1 : 0) +
      (this.phonesReady() ? 1 : 0) +
      (this.unpaidReady() ? 1 : 0) +
      (this.creating() ? filled([this.companyName(), this.ownerEmail()]) : 0) +
      filled(Object.values(this.ownerEmails()))
    );
  });

  constructor() {
    // What another operator, an owner or the worker changes about a company shows here at once: the platform's channel
    // says it by kind alone, an owner joining or a grant opened in any company included.
    inject(LiveChanges).reloadOn(
      PLATFORM_KINDS,
      () =>
        Promise.all([
          this.platform.refresh(),
          this.payments.loadWaiting(),
          this.workingCompanies.load(),
        ]),
      this.destroyRef,
    );
    this.unsaved.declare(this.cardChanges);
    // What the platform refused of the support channels, said under each field by the form itself.
    effect(() => {
      const held = this.platform.refused();
      const form = this.supportForm();
      if (held.at !== 'settings' || form === undefined) return;
      const refusals = held.refusals.flatMap((refusal) =>
        refusal.field.startsWith('support.')
          ? [{ ...refusal, field: refusal.field.slice('support.'.length) }]
          : [],
      );
      if (refusals.length > 0) untracked(() => form.showRefused(refusals));
    });
    inject(ScreenActions).declare(this.sheetActions);
    effect(() => {
      const shown = this.openedId();
      untracked(() => {
        void this.platform.showCompany(shown);
        void this.leaveTerms(shown);
      });
    });
    // Gone from the platform since, or named by an old link: its sheet would offer actions on nothing.
    effect(() => {
      const gone = this.platform.gone();
      if (gone === null || gone !== this.openedId()) return;
      untracked(() => {
        this.feedback.failure('platform.companies.gone');
        void this.router.navigate(['.'], {
          relativeTo: this.route,
          queryParams: { company: null },
          queryParamsHandling: 'merge',
        });
      });
    });
  }

  async ngOnInit(): Promise<void> {
    // The words a setting's bounds and refusals are said in beyond the platform's own texts, a bound among the form
    // refusals every form shares; a failure to read them leaves each field saying « Valeur refusée. », as every form
    // does for a reason it has no words for.
    for (const part of [SETTING_REFUSAL_TEXTS, FORM_REFUSAL_TEXTS]) {
      void this.texts.open(part).catch(() => {
        // failure-kept: a read of words, as said above.
      });
    }
    await Promise.all([this.platform.load(), this.workingCompanies.load()]);
    await this.payments.loadWaiting();
  }

  protected async readPaymentsAgain(): Promise<void> {
    await this.payments.loadWaiting();
  }

  protected async readGrantsAgain(): Promise<void> {
    await this.workingCompanies.load();
  }

  /** Opens a company support may read, read-only, in this session, then its home. */
  protected async openGrant(companyId: string): Promise<void> {
    if (await this.workingCompanies.switchTo(companyId)) await this.router.navigateByUrl('/');
  }

  /**
   * What a number's field says under it: why what is typed cannot be saved, else what the platform refused it with,
   * else nothing (its bounds are hinted instead).
   */
  protected numberSaid(held: PlatformNumber): FieldVerdict | null {
    return numberVerdict(held, this.numberTyped(held)) ?? this.refusalOf('settings', held.key);
  }

  /** The refusal the platform answered a field written from that place with, in the screens' words. */
  protected refusalOf(at: string, field: string): FieldVerdict | null {
    const held = this.platform.refused();
    if (held.at !== at) return null;
    const refusal = held.refusals.find((each) => each.field === field);
    if (refusal === undefined) return null;
    const key = `import.rejections.${refusal.reason ?? ''}`;
    const known = refusal.reason !== null && this.translate.instant(key) !== key;
    return {
      key: known ? key : 'import.rejections.invalid_value',
      params: refusalParams(this.translate, refusal.params),
    };
  }

  /** What was typed is kept as typed, so a wrong count is said under its field, never put back to one unseen. */
  protected typedPeriods(declarationId: string, event: Event): void {
    const periods = typedCount(this.typed(event));
    this.periodsFor.update((held) => ({ ...held, [declarationId]: periods }));
  }

  /** Why the periods typed for a declaration cannot be confirmed, or null while they can (one until something is typed). */
  protected periodsSaid(payment: WaitingPayment): FieldVerdict | null {
    return numberVerdict(periodsOf(payment), this.periodsFor()[payment.id]);
  }

  /**
   * Confirming carries the company's covered time forward by that many periods, so it asks first, naming the company
   * and the periods; a wrong count is corrected in the company's terms, which is why it says « corrigeable ».
   */
  protected askConfirmPayment(payment: WaitingPayment): void {
    if (this.periodsSaid(payment) !== null) {
      this.focus(`payment-periods-${payment.id}`);
      return;
    }
    const periods = this.periodsFor()[payment.id] ?? 1;
    this.ask(
      {
        kind: 'corrigeable',
        title: 'platform.payments.confirm_title',
        message: 'platform.payments.confirm_message',
        messageParams: { name: payment.companyName, periods: String(periods) },
        confirmLabel: 'platform.payments.confirm',
        keepLabel: 'platform.payments.keep',
      },
      () => void this.confirmPayment(payment.id, periods),
    );
  }

  /** Rejecting ends at once the hold the declaration kept on the company, which may then lose its access. */
  protected askRejectPayment(payment: WaitingPayment): void {
    this.ask(
      {
        kind: 'corrigeable',
        title: 'platform.payments.reject_title',
        message: 'platform.payments.reject_message',
        messageParams: { name: payment.companyName },
        confirmLabel: 'platform.payments.reject',
        keepLabel: 'platform.payments.keep',
      },
      () => void this.rejectPayment(payment.id),
    );
  }

  private async confirmPayment(declarationId: string, periods: number): Promise<void> {
    if (await this.payments.confirm(declarationId, periods, null)) {
      this.feedback.effect('platform.payments.confirmed', {}, 'corrigeable');
      await this.platform.load();
    } else {
      await this.decisionFailed();
    }
  }

  private async rejectPayment(declarationId: string): Promise<void> {
    if (await this.payments.reject(declarationId, null)) {
      this.feedback.effect('platform.payments.rejected', {}, 'corrigeable');
      await this.platform.load();
    } else {
      await this.decisionFailed();
    }
  }

  /**
   * A decision that did not land is said, and the queue read again: the row the operator acted on may have been
   * decided meanwhile by another operator, whose decision the queue then shows. A proof the operator gave up was said
   * by its own dialog, and a failure an interceptor said leaves no error.
   */
  private async decisionFailed(): Promise<void> {
    const code = this.payments.error();
    if (code !== null && code !== 'step_up_required') {
      const refusal = this.payments.refusals().find((one) => one.reason !== null);
      if (refusal === undefined) {
        const said = refusalKey('licensing.errors', code);
        this.feedback.failure(said.key, said.params);
      } else {
        sayRefusal(this.feedback, this.translate, refusal);
      }
    }
    await this.payments.loadWaiting();
  }

  /** The shared confirmation, the one every declared action asks through. */
  private ask(confirm: ActionConfirm, run: () => void): void {
    if (this.busy()) return;
    runAction({ run, confirm }, (asked) =>
      this.dialog
        .open<ConfirmDialog, ActionConfirm, boolean>(ConfirmDialog, {
          data: asked,
          autoFocus: 'dialog',
        })
        .afterClosed(),
    );
  }

  /** Why the platform did not take each switch last turned, said under it: the page's own line may be out of sight. */
  protected readonly switchesRefused = signal<Readonly<Record<string, FieldError | null>>>({});

  /** A switch the platform did not take goes back where it was, rather than showing a value nothing holds. */
  protected async turn(key: PlatformSwitch, event: MatSlideToggleChange): Promise<void> {
    this.switchesRefused.update((held) => ({ ...held, [key]: null }));
    if (await this.platform.setSwitch(key, event.checked)) return;
    event.source.checked = !event.checked;
    const said = this.takeRefusal();
    this.switchesRefused.update((held) => ({ ...held, [key]: said }));
  }

  /** What the page's line would say of the write just refused, taken off it to be said where it was asked from. */
  private takeRefusal(): FieldError | null {
    const [refusal] = this.platform.refused().refusals;
    const said =
      refusal === undefined || !worded(this.translate, refusal) || this.platform.error() === null
        ? this.errorSaid()
        : refusedError(this.translate, refusal);
    this.platform.clearError();
    return said;
  }

  /**
   * An action refused on a company or an account, wherever down the page its row is: said as a toast, the page's line
   * being out of sight. A proof the operator gave up is said by the line, which stays until something is done.
   */
  private actionRefused(): void {
    if (this.platform.error() === 'step_up_required') return;
    const said = this.takeRefusal();
    if (said !== null) this.feedback.failure(said.key, said.params);
  }

  /** The address a tab opens: its own name and none of the words another list left behind. */
  protected tabParams(tab: PlatformTab): Record<string, string | null> {
    return {
      tab: tab === 'overview' ? null : tab,
      ...Object.fromEntries(LIST_PARAMS.map((key) => [key, null])),
    };
  }

  protected tone(company: PlatformCompanyRow): StatusTone {
    return COMPANY_TONES[companyStatusShown(company)] ?? 'neutral';
  }

  /** The status as the operator reads it, a company refused before it opened included. */
  protected readonly statusShown = companyStatusShown;

  protected onCompaniesQuery(query: ListQuery): void {
    void this.platform.loadCompanies(companySearch(query));
  }

  protected onAccountsQuery(query: ListQuery): void {
    void this.platform.loadAccounts(accountSearch(query));
  }

  /** Done, the toast names the person and says the word its question said; refused, it says why. */
  protected async act(row: PlatformAccountRow, action: AccountAction): Promise<void> {
    if (!(await this.platform.actOnAccount(row.id, action))) {
      this.actionRefused();
      return;
    }
    const key = `platform.accounts.done.${ACCOUNT_DONE[action]}`;
    const params = { name: row.displayName };
    const kind = this.accountsList()
      .actions?.find((declared) => declared.id === action)
      ?.confirm?.(row).kind;
    if (kind === undefined) {
      this.feedback.success(key, params);
    } else {
      this.feedback.effect(key, params, kind);
    }
  }

  /** Shows the form opening a company, the cursor in its first field when a press asked for it, or folds it. */
  protected showForm(shown: boolean): void {
    this.creating.set(shown);
    if (!shown) return;
    afterNextRender(
      () => {
        const form = this.companyForm()?.nativeElement;
        if (form !== undefined) this.lastPress.focusFirstField(form);
      },
      { injector: this.injector },
    );
  }

  /**
   * Opening asks the operator to prove who is at the screen, and the API asks it before it reads what was sent: a name
   * or an address the screen knows to be wrong is said under its field first, which takes the cursor, and nothing is
   * sent.
   */
  protected async open(): Promise<void> {
    const name = typedText(this.companyName());
    const email = typedText(this.ownerEmail());
    const refused = [companyNameRefusal(name), ownerEmailRefusal(email)].filter(
      (refusal) => refusal !== null,
    );
    if (refused.length > 0) {
      this.platform.refuse('new-company', refused);
      this.focus(refused[0]?.field === 'name' ? 'platform-company-name' : 'platform-company-owner');
      return;
    }
    const outcome = await this.platform.openCompany(name, this.companyCountry(), email);
    if (outcome === null) {
      const at = this.platform.refused();
      if (at.at !== 'new-company') return;
      if (at.refusals.some((refusal) => refusal.field === 'name'))
        this.focusOnceDrawn('platform-company-name');
      else if (at.refusals.some((refusal) => refusal.field === 'email'))
        this.focusOnceDrawn('platform-company-owner');
      return;
    }
    // Typed again while it was on its way, the form holds the next company, not the one just opened.
    if (typedText(this.companyName()) === name && typedText(this.ownerEmail()) === email) {
      this.companyName.set('');
      this.ownerEmail.set('');
      this.creating.set(false);
    }
    if (outcome.invited) {
      this.feedback.success('platform.companies.invited', { email });
      return;
    }
    // The company exists: opened again it would be refused as a name taken. Its sheet, where an owner is invited,
    // opens on the address just typed, and what was not done stays said until it is closed.
    this.ownerEmails.update((typed) => ({ ...typed, [outcome.companyId]: email }));
    this.feedback.failure('platform.companies.opened_uninvited', { name, email });
    await this.router.navigate(['.'], {
      relativeTo: this.route,
      queryParams: { company: outcome.companyId },
      queryParamsHandling: 'merge',
    });
  }

  /**
   * Whether the sheet asks for an owner's address: only a company with no owner is given one from here, as its owners
   * invite the next ones. An address being typed when an owner arrives stays, sent or cleared by the one who typed it.
   */
  protected invitesOwner(company: { readonly id: string; readonly owners: readonly string[] }) {
    return company.owners.length === 0 || (this.ownerEmails()[company.id] ?? '') !== '';
  }

  /** As opening does: an address the screen knows to be wrong is said under it before any proof is asked. */
  protected async invite(company: { readonly id: string; readonly name: string }): Promise<void> {
    const email = typedText(this.ownerEmails()[company.id] ?? '');
    const refused = ownerEmailRefusal(email);
    if (refused !== null) {
      this.platform.refuse(`owner:${company.id}`, [refused]);
      this.focus(`owner-email-${company.name}`);
      return;
    }
    if (await this.platform.inviteOwner(company.id, email)) {
      this.feedback.success('platform.companies.invited', { email });
      if (typedText(this.ownerEmails()[company.id] ?? '') === email)
        this.ownerEmails.update((typed) => ({ ...typed, [company.id]: '' }));
      return;
    }
    const held = this.platform.refused();
    if (held.at === `owner:${company.id}` && held.refusals.some(({ field }) => field === 'email'))
      this.focusOnceDrawn(`owner-email-${company.name}`);
  }

  /**
   * An invitation sent to a mistyped address is taken back before that address can join. Sending it again makes a new
   * one, with a new link and a new expiry, so it is offered as « Inviter de nouveau », never as an undo, and says it.
   */
  protected async withdrawOwner(
    company: { readonly id: string; readonly owners: readonly string[] },
    invitation: { readonly id: string; readonly email: string },
  ): Promise<void> {
    if (await this.platform.withdrawOwnerInvitation(company.id, invitation.id)) {
      this.feedback.effect(
        'platform.companies.owner_withdrawn',
        { email: invitation.email },
        'corrigeable',
        // Its owners invite the next ones, so the platform could not send it again.
        company.owners.length > 0
          ? undefined
          : {
              key: 'platform.companies.invite_again',
              run: () => void this.inviteAgain(company.id, invitation.email),
            },
      );
    }
  }

  /** An owner invitation never received or run out, sent again: the new one replaces it. */
  protected sendOwnerInvitationAgain(companyId: string, email: string): void {
    void this.inviteAgain(companyId, email);
  }

  private async inviteAgain(companyId: string, email: string): Promise<void> {
    if (await this.platform.inviteOwner(companyId, email)) {
      this.feedback.success('platform.companies.invited', { email });
    } else {
      this.saidOnceLeft();
    }
  }

  /** A way back pressed on a toast that outlived the page, and refused: said as a toast, its line being gone. */
  private saidOnceLeft(): void {
    if (this.destroyRef.destroyed)
      saidOfTheOneLeft(this.feedback, 'platform.errors', this.platform);
  }

  /** The same once the answer is drawn: the button pressed lost the cursor while it waited for it. */
  private focusOnceDrawn(testId: string): void {
    onceDrawn(this.injector, () => this.focus(testId));
  }

  /** Puts the cursor in the field a refusal was said under; a company's name may hold any character, so no selector. */
  private focus(testId: string): void {
    const fields = this.host.nativeElement.querySelectorAll<HTMLInputElement>('input[data-testid]');
    [...fields].find((field) => field.dataset['testid'] === testId)?.focus();
  }

  /** A field typed in again: what the platform refused it with no longer says what it holds. */
  protected forget(field: string | undefined): void {
    if (field !== undefined) this.platform.forgetRefusal(field);
  }

  protected typedOwner(companyId: string, event: Event): void {
    const value = this.typed(event);
    this.forget('email');
    this.ownerEmails.update((typed) => ({ ...typed, [companyId]: value }));
  }

  protected typed(event: Event): string {
    return (event.target as HTMLInputElement).value;
  }

  /** Opens a company's terms or folds them, once those typed in the open panel may be lost. */
  protected async toggleSubscription(companyId: string): Promise<void> {
    const folds = this.openedSubscription() === companyId;
    const left = await this.unsaved.leaving(this.termsTyped(), () => {
      if (folds) this.platform.closeSubscription();
    });
    if (!left || folds) return;
    await this.platform.openSubscription(companyId);
    this.showTerms(this.subscription());
  }

  /**
   * The sheet left the company whose panel is open, for another company or for none: its terms would sit typed where
   * nobody sees them, so they are asked about, and staying goes back to that sheet.
   */
  private async leaveTerms(shown: string | null): Promise<void> {
    const held = this.openedSubscription();
    if (held === null || shown === held) return;
    const left = await this.unsaved.leaving(this.termsTyped(), () => {
      if (this.openedSubscription() === held) this.platform.closeSubscription();
    });
    if (left) return;
    await this.router.navigate([], {
      relativeTo: this.route,
      queryParams: { tab: 'companies', company: held },
      queryParamsHandling: 'merge',
    });
  }

  /** The panel shows the terms held, what the API kept rather than what was typed, with nothing left to settle. */
  private showTerms(held: PlatformSubscriptionRow | null): void {
    const values = subscriptionValues(held);
    this.subscriptionGroup.set(buildFormGroup(this.subscriptionDescriptor, values));
  }

  /** Typed or chosen in a card: what the platform refused it with no longer says what it holds. */
  protected typeSetting(key: string, value: string): void {
    this.settingsTyped.type(key, value);
    this.forget(key);
  }

  protected async saveDemoMost(): Promise<void> {
    const held = this.platform.demo()?.most ?? null;
    const typed = this.numberTyped(held);
    if (held === null || typed === null || !this.demoMostReady()) return;
    await this.saveTyped(
      [held.key],
      () => this.platform.saveDemoMost(typed),
      'platform.demo.saved',
    );
  }

  protected async saveImportRows(): Promise<void> {
    const held = this.platform.imports()?.rows ?? null;
    const typed = this.numberTyped(held);
    if (held === null || typed === null || !this.importRowsReady()) return;
    await this.saveTyped(
      [held.key],
      () => this.platform.saveImportRows(typed),
      'platform.imports.saved',
    );
  }

  protected async saveCountry(): Promise<void> {
    const held = this.platform.country();
    const picked = this.picked(held);
    if (held === null || picked === null) return;
    await this.saveTyped(
      [held.key],
      () => this.platform.saveCountry(picked),
      'platform.country.saved',
    );
  }

  protected async savePhones(): Promise<void> {
    const held = this.platform.phones();
    const picked = this.picked(held);
    if (held === null || picked === null) return;
    await this.saveTyped(
      [held.key],
      () => this.platform.savePhones(picked as PhonesOutsideRanges),
      'platform.phones.saved',
    );
  }

  protected async saveUnpaid(): Promise<void> {
    const held = this.platform.unpaid();
    const picked = this.picked(held);
    if (held === null || picked === null) return;
    await this.saveTyped(
      [held.key],
      () => this.platform.saveUnpaid(picked as UnpaidMode),
      'platform.unpaid.saved',
    );
  }

  protected async saveDelays(): Promise<void> {
    const changes = this.delayChanges();
    if (changes === null) return;
    await this.saveTyped(
      Object.keys(changes),
      () => this.platform.saveDelays(changes),
      'platform.delays.saved',
    );
  }

  /** One card's save: what is typed again before it answers stays typed over what was saved. */
  private async saveTyped(
    keys: readonly string[],
    save: () => Promise<boolean>,
    done: string,
  ): Promise<void> {
    const typed = this.settingsTyped.typed();
    const sent = Object.fromEntries(keys.map((key) => [key, typed[key] ?? '']));
    if (await this.settingsTyped.saving(sent, save)) this.feedback.success(done);
    else this.savedSince();
  }

  /**
   * Gives one setting back to its default as the company settings do: never said as « enregistré », nothing asked first,
   * the toast naming the setting and offering the value back, saved again on the version the reset left.
   */
  protected async resetSetting(key: string): Promise<void> {
    const held = this.overrides().find((row) => row.key === key);
    if (held === undefined || this.busy()) return;
    const label: string = this.translate.instant(held.labelKey);
    if (!(await this.platform.resetSetting(key))) {
      // Another operator set or forgot it since it was read: the list now shows that, and nothing was reset.
      this.savedSince();
      return;
    }
    this.feedback.success(
      'settings.overrides.reset_done',
      { label },
      {
        key: 'settings.overrides.undo',
        run: () =>
          void this.platform.putBackSetting(key, held.value as FieldValue).then((back) => {
            // Set by another operator since the reset, the value is theirs and is said so; any other refusal is the page's line.
            if (back) this.feedback.success('settings.overrides.put_back', { label });
            else {
              this.savedSince();
              this.saidOnceLeft();
            }
          }),
      },
    );
  }

  protected async saveSupport(values: FormValues): Promise<void> {
    const saved = this.platform.support();
    if (saved === null) return;
    const changes = Object.fromEntries(
      SUPPORT_CHANNELS.flatMap((channel) => {
        const typed = typedText(String(values[channel] ?? ''));
        return typed === saved[channel] ? [] : [[channel, typed]];
      }),
    );
    if (Object.keys(changes).length === 0) return;
    const showed = this.supportSync.sending();
    if (await this.platform.saveSupport(changes)) {
      const group = this.supportGroup();
      if (group !== null) this.supportSync.savedHere(group, showed);
      this.feedback.success('platform.support.saved');
    } else if (this.platform.error() === 'record_changed') {
      this.platform.clearError();
      await this.supportSync.changedMeanwhile();
    }
  }

  /** Another operator saved a key of the form since it was read: the form now shows that, and nothing here was kept. */
  private savedSince(): void {
    if (this.platform.error() !== 'record_changed') return;
    this.platform.clearError();
    this.feedback.failure('live.saved_since');
  }

  /**
   * Refused as saved since by another operator, the panel takes what they changed where nothing was typed, keeps what
   * was typed, and offers both ways a term both changed; the next save names their version.
   */
  protected async saveSubscription(companyId: string, values: FormValues): Promise<void> {
    // The version the panel stands on, not the last read: terms read again and not yet merged are not what it shows.
    const version = this.subscriptionSync.version() ?? 0;
    const showed = this.subscriptionSync.sending();
    if (await this.platform.saveSubscription(companyId, subscriptionTerms(values), version)) {
      this.subscriptionSync.savedHere(this.subscriptionGroup(), showed);
      this.feedback.success('platform.subscription.saved');
    } else if (this.platform.error() === 'record_changed') {
      this.platform.clearError();
      await this.subscriptionSync.changedMeanwhile();
    } else {
      // Each term the API refused is marked under it, which the page line « corrigez les champs marqués » points at.
      const held = this.platform.refused();
      if (held.at === 'subscription') this.subscriptionForm()?.showRefused(held.refusals);
    }
  }

  /** A term both changed, settled: theirs is taken into the field, or what was typed stays. */
  protected resolveTerm(resolution: { field: string; choice: 'theirs' | 'mine' }): void {
    this.subscriptionSync.resolve(this.subscriptionGroup(), resolution);
  }

  /**
   * Stopping erases the company's terms, which nothing keeps afterwards (the audit names them only), so it asks first
   * as « définitif », naming the company; managing it again means typing its terms anew.
   */
  protected askStopSubscription(company: PlatformCompanyRow): void {
    const version = this.subscription()?.version;
    if (version === undefined) return;
    this.ask(
      {
        kind: 'definitif',
        title: 'platform.subscription.stop_title',
        message: 'platform.subscription.stop_message',
        messageParams: { name: company.name },
        confirmLabel: 'platform.subscription.stop',
        keepLabel: 'platform.subscription.keep',
      },
      () => void this.stopSubscription(company, version),
    );
  }

  private async stopSubscription(company: PlatformCompanyRow, version: number): Promise<void> {
    if (await this.platform.stopSubscription(company.id, version)) {
      this.feedback.effect('platform.subscription.stopped', { name: company.name }, 'definitif');
      this.showTerms(null);
    } else if (this.platform.error() === 'record_changed') {
      this.platform.clearError();
      await this.subscriptionSync.changedMeanwhile();
    }
  }

  /** Opened, the toast names the company with the word its question said; refused, it says why. */
  private async approve(company: PlatformCompanyRow): Promise<void> {
    const done = company.status === 'suspended' && company.opened ? 'restored' : 'approved';
    if (await this.platform.approve(company.id)) {
      this.feedback.effect(
        `platform.companies.done.${done}`,
        { name: company.name },
        this.companyKind('approve'),
      );
    } else {
      this.actionRefused();
    }
  }

  private async suspend(company: PlatformCompanyRow): Promise<void> {
    const reason = await firstValueFrom(
      this.dialog
        .open<ConfirmDialog, ActionConfirm, boolean | string>(ConfirmDialog, {
          data: suspendQuestion(company),
          autoFocus: 'dialog',
        })
        .afterClosed(),
    );
    if (typeof reason !== 'string') return;
    const verb = suspendVerb(company);
    const done = { reject: 'rejected', suspend: 'suspended', change_reason: 'reason_changed' }[
      verb
    ];
    if (await this.platform.reject(company.id, typedText(reason) === '' ? null : reason)) {
      this.feedback.effect(
        `platform.companies.done.${done}`,
        { name: company.name },
        this.companyKind(verb === 'change_reason' ? 'change_reason' : 'suspend'),
      );
    } else {
      this.actionRefused();
    }
  }

  /** The kind a company action's question says, read from its one declaration. */
  private companyKind(id: string): ActionKind {
    const effect = this.companyRecordActions.find((action) => action.id === id)?.effect;
    return effect?.kind === 'corrigeable' || effect?.kind === 'definitif'
      ? effect.kind
      : 'annulable';
  }
}
