// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  ElementRef,
  inject,
  input,
  type OnInit,
  signal,
  viewChild,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatButtonToggleModule } from '@angular/material/button-toggle';
import { FormsModule, NgModel } from '@angular/forms';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { type MatSlideToggleChange, MatSlideToggleModule } from '@angular/material/slide-toggle';
import { MatTabsModule } from '@angular/material/tabs';
import { Router, RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { MfaLockout } from '../auth/mfa-lockout';
import { PasskeyClient } from '../auth/passkey-client';
import { SCANNING_MODULE } from '../shared/scan/scanning-module';
import type { PasswordChangeOutcome } from '../auth/auth-types';
import { CompanyFacade } from '../company/company-facade';
import { AccountDeletion } from './account-deletion';
import { AccountEmail } from './account-email';
import { AccountName } from './account-name';
import { ConnectedDevices } from './connected-devices';
import { NotificationChoices } from './notification-choices';
import {
  DEFAULT_SHORTCUTS,
  SHELL_SHORTCUTS,
  type ShellKeyRefusal,
  type ShellShortcut,
  shellKeyRefusal,
} from '../shared/actions/shortcuts';
import { Select, type SelectOption } from '../shared/form/select';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { keyName } from '../shared/actions/shortcuts-sheet';
import {
  DATE_FORMATS,
  type DateFormat,
  NUMBER_FORMATS,
  type NumberStyle,
  todayIn,
} from '../shared/i18n/format';
import { Feedback } from '../shared/feedback/feedback';
import { FormatFacade } from '../shared/i18n/format-facade';
import { LanguageFacade } from '../shared/i18n/language-facade';
import { languageChoices } from '../shared/i18n/language-options';
import { ScanGap, suggestGap } from '../shared/scan/scan-gap';
import { SCAN_GAP_MS } from '../shared/scan/scan-wedge';
import { ScanMinLength, SCAN_MIN_LENGTH_CHOICES } from '../shared/scan/scan-min-length';
import { SCAN_MIN_LENGTH } from '../shared/scan/scan-wedge';
import { SettingsFacade } from '../shared/settings/settings-facade';
import {
  type Density,
  PRESENTATION,
  type SchemePreference,
  SUPPORTED_LANGUAGES,
} from '../shared/settings/settings-registry';
import { THEME_PRESETS, type ThemePreset } from '../shared/theme/neutral-ramp';
import { TEXT_SIZES, type TextSize } from '../shared/theme/text-size';
import { ThemeFacade } from '../shared/theme/theme-facade';
import { PasswordToggle } from '../shared/form/password-toggle';
import { RefusedField } from '../shared/form/refused-field';
import { PasswordRule, shorterThanRule } from '../shared/password/password-rule';
import { SpentBudget } from '../shared/errors/spent-budget';
import { RefusalPipe } from '../shared/errors/refusal-pipe';

/** Why a key typed in Préférences was not kept: the shell's own reasons, or another action has it already. */
type KeyRefusal = ShellKeyRefusal | 'taken';

/** The page's tabs, in the order the round-6 account board draws them. */
export const ACCOUNT_TABS = ['security', 'preferences', 'device', 'notifications'] as const;
export type AccountTab = (typeof ACCOUNT_TABS)[number];

/**
 * The field a refusal of a new password concerns, said and outlined there; one missing is at no field's fault. Two
 * passwords that differ are the screen's own refusal, said under the second before anything is sent.
 */
const PASSWORD_PROBLEM_FIELDS: Readonly<
  Partial<Record<Extract<PasswordChangeOutcome, string>, 'current' | 'new' | 'again'>>
> = {
  current_password: 'current',
  too_short: 'new',
  too_long: 'new',
  unchanged: 'new',
  breached: 'new',
};

/**
 * « Mon compte » (docs/SPEC.md § 7, 2026-09-25 17:22; the round-6 account boards): the person's own account, apart
 * from any company. Sécurité leads to the two-step check; Préférences holds the display choices, « Montrer ce qui
 * arrive », « Entreprise à l’ouverture » and the keyboard shortcuts; « Cet appareil » what belongs to the device in hand,
 * the scan's beep and the scanner gap test; « Notifications » what the bell counts, company by company. The tab is in the address (`?tab=`), so a link can open the right one.
 */
@Component({
  selector: 'app-account-page',
  imports: [
    RefusalPipe,
    PasswordToggle,
    MfaLockout,
    AccountDeletion,
    AccountEmail,
    AccountName,
    ConnectedDevices,
    NotificationChoices,
    MatButtonModule,
    MatButtonToggleModule,
    FormsModule,
    MatFormFieldModule,
    Select,
    MatIconModule,
    MatInputModule,
    RefusedField,
    MatSlideToggleModule,
    MatTabsModule,
    RouterLink,
    TranslatePipe,
  ],
  templateUrl: './account-page.html',
  // « Taille du texte »: each choice shows « Aa » at the size it gives, the root's own steps (styles.scss).
  styles: [
    `
      .twes-text-sample {
        font-weight: var(--font-weight-semibold);
      }
      .twes-text-sample[data-size='112'] {
        font-size: var(--twes-text-size-112);
      }
      .twes-text-sample[data-size='125'] {
        font-size: var(--twes-text-size-125);
      }
    `,
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AccountPage implements OnInit {
  protected readonly theme = inject(ThemeFacade);
  /** When a spent budget may be tried again, which its refusal says. */
  protected readonly budget = inject(SpentBudget);
  protected readonly language = inject(LanguageFacade);
  private readonly company = inject(CompanyFacade);
  private readonly auth = inject(AuthFacade);
  private readonly router = inject(Router);
  private readonly feedback = inject(Feedback);

  protected readonly passwordCurrent = signal('');
  protected readonly passwordNew = signal('');
  protected readonly passwordAgain = signal('');
  protected readonly passwordBusy = signal(false);
  /** Why the last attempt did not go through, as the API answered it. */
  protected readonly passwordProblem = signal<PasswordChangeOutcome | null>(null);
  private readonly passwordRule = inject(PasswordRule);
  /** The shortest new password the API takes, said in the hint and the refusal once read. */
  protected readonly passwordMin = computed(() => this.passwordRule.lengths()?.minLength ?? null);
  /** Each new-password field once left (or tried): what is wrong in it is said under it from then on. */
  protected readonly passwordNewLeft = signal(false);
  protected readonly passwordAgainLeft = signal(false);
  /** The new password is shorter than the API takes: said under it, and nothing is sent. */
  protected readonly passwordNewShort = computed(() =>
    shorterThanRule(this.passwordNew(), this.passwordMin()),
  );
  /** The second entry differs from the first: said under it, and nothing is sent. */
  protected readonly passwordAgainDiffers = computed(
    () => this.passwordAgain() !== '' && this.passwordAgain() !== this.passwordNew(),
  );
  private readonly nameForm = viewChild(AccountName);
  private readonly emailForm = viewChild(AccountEmail);
  private readonly passwordNewField = viewChild<ElementRef<HTMLInputElement>>('passwordNewField');
  private readonly passwordAgainField =
    viewChild<ElementRef<HTMLInputElement>>('passwordAgainField');
  private readonly passwordCurrentField =
    viewChild<ElementRef<HTMLInputElement>>('passwordCurrentField');
  /** The field the API's last refusal concerns, said under it and outlined; null for one no field is at fault for. */
  protected readonly passwordProblemAt = computed(() => {
    const problem = this.passwordProblem();
    return typeof problem === 'string' ? (PASSWORD_PROBLEM_FIELDS[problem] ?? null) : null;
  });
  /** A refusal no field is at fault for (too many tries, no answer), said under the form. */
  protected readonly passwordProblemUnplaced = computed(() =>
    this.passwordProblemAt() === null ? this.passwordProblem() : null,
  );
  protected readonly passwordReady = computed(
    () => this.passwordCurrent() !== '' && this.passwordNew() !== '' && this.passwordAgain() !== '',
  );
  /** The password fields typed in: leaving or reloading would lose them, so the page is held while any holds something. */
  private readonly passwordTyped = computed(
    () =>
      [this.passwordCurrent(), this.passwordNew(), this.passwordAgain()].filter(
        (typed) => typed !== '',
      ).length,
  );

  /** The tab from the address; an unknown one opens the first. */
  readonly tab = input<string | undefined>(undefined);

  /**
   * The tabs shown: « Cet appareil » goes with the scanner, which is all it holds. While the company is shut the page is
   * read outside the shell, and only « Sécurité » stays: every other tab reads or writes the company's settings, which
   * it refuses.
   */
  protected readonly tabs = computed(() =>
    this.auth.companyClosed()
      ? ACCOUNT_TABS.filter((tab) => tab === 'security')
      : ACCOUNT_TABS.filter((tab) => tab !== 'device' || this.scanning()),
  );
  protected readonly languages = SUPPORTED_LANGUAGES;
  protected readonly schemes: readonly SchemePreference[] = ['auto', 'light', 'dark'];
  protected readonly densities: readonly Density[] = ['comfortable', 'compact'];

  protected readonly selected = computed(() =>
    Math.max(0, this.tabs().indexOf(this.tab() as AccountTab)),
  );
  protected readonly twoFactorOn = computed(() => this.auth.me()?.mfa.enrolled === true);
  /** What the lock-out warning reads; its two actions are done on the two-step page. */
  protected readonly mfa = computed(() => this.auth.me()?.mfa ?? null);
  private readonly passkeyClient = inject(PasskeyClient);
  /** A passkey offered only where this browser, at this address, can use one. */
  protected readonly passkeysSupported = computed(() => this.passkeyClient.supported());
  /** The address the installation's passkeys work at, when this page's is not one. */
  protected readonly passkeysElsewhere = computed(() => this.passkeyClient.elsewhere());
  /** A demo visitor's throwaway account takes no password, second factor nor deletion of its own: the API refuses them. */
  protected readonly demo = computed(() => this.auth.me()?.user.demo === true);

  private readonly settings = inject(SettingsFacade);
  /** The scanner is a module (docs/SPEC.md § 7, 2026-10-06 21:02): off, its preferences have nothing to set. */
  protected readonly scanning = computed(() => this.auth.hasModule(SCANNING_MODULE));
  protected readonly scanFeedback = this.settings.value(PRESENTATION.scanFeedback);
  /** The shell's single keys as this person has them (docs/SPEC.md § 7, 2026-09-24 22:51, row 125). */
  protected readonly keys = this.settings.value(PRESENTATION.shortcuts);
  protected readonly shellShortcuts = SHELL_SHORTCUTS;
  /** How days and figures are written, the language's until the person chooses (docs/SPEC.md § 7, row 130). */
  protected readonly dateFormat = this.settings.value(PRESENTATION.dateFormat);
  protected readonly numberFormat = this.settings.value(PRESENTATION.numberFormat);
  protected readonly dateFormats = DATE_FORMATS;
  protected readonly numberFormats = NUMBER_FORMATS;

  /** What each preference Select offers; the language dropdown names each language itself, in its own words. */
  protected readonly languageOptions = languageChoices(this.languages, 'account-language-option');
  protected readonly schemeOptions = this.choices('scheme', this.schemes);
  protected readonly themePresetOptions = this.choices('theme-preset', THEME_PRESETS);
  protected readonly densityOptions = this.choices('density', this.densities);
  protected readonly textSizes = TEXT_SIZES;
  protected readonly dateFormatOptions = this.choices('date-format', this.dateFormats);
  protected readonly numberFormatOptions = this.choices('number-format', this.numberFormats);
  protected readonly companyOptions = computed<SelectOption[]>(() =>
    this.companies().map((company) => ({
      value: company.id,
      label: company.name,
      ownWords: true,
      testId: `account-company-option-${company.id}`,
    })),
  );

  private choices(key: string, values: readonly string[]): SelectOption[] {
    return values.map((value) => ({
      value,
      label: `settings.choices.presentation.${key}.${value}`,
      testId: `account-${key}-option-${value}`,
    }));
  }
  private readonly format = inject(FormatFacade);
  /** Today and an amount as they will read under the two choices, « Selon la langue » included. */
  protected readonly formatPreview = computed(() => ({
    day: this.format.day(todayIn(this.auth.me()?.company?.timezone)),
    amount: this.format.amount('1234.56', 2),
  }));
  protected readonly keyName = keyName;
  /** Why the key last typed in a field was not kept; forgotten once one is. */
  protected readonly keyRefusals = signal<Partial<Record<ShellShortcut, KeyRefusal>>>({});
  protected readonly customisedKeys = computed(() =>
    SHELL_SHORTCUTS.some((name) => this.keys()[name] !== DEFAULT_SHORTCUTS[name]),
  );

  protected readonly companies = this.company.companies;
  /** Pinning means something only to somebody in several companies. */
  protected readonly canPin = computed(() => this.companies().length > 1);

  protected readonly scanGap = inject(ScanGap);
  protected readonly defaultGap = SCAN_GAP_MS;
  protected readonly scanMinLength = inject(ScanMinLength);
  protected readonly defaultMinLength = SCAN_MIN_LENGTH;
  /** The lengths offered, each said as its number, the default named as the gap's is, so it can be found again. */
  protected readonly minLengthOptions: SelectOption[] = SCAN_MIN_LENGTH_CHOICES.map((length) => ({
    value: String(length),
    label:
      length === SCAN_MIN_LENGTH
        ? 'account.scanner.min_length_default'
        : 'account.scanner.min_length_option',
    params: { count: length },
    testId: `account-scanner-min-length-option-${length}`,
  }));
  /** The gap measured from the last burst typed into the test field, or null when it measured nothing yet. */
  protected readonly suggestion = signal<number | null>(null);
  /** Whether the last try read nothing from a scanner, such as keys a hand typed. */
  protected readonly measuredNothing = signal(false);
  private scannerKeys: number[] = [];

  /** Times the keys typed into the test field; an Enter ends the try, as a scanner's does. */
  protected measure(event: KeyboardEvent): void {
    if (event.key === 'Enter') {
      event.preventDefault();
      const suggested = suggestGap(this.scannerKeys);
      this.suggestion.set(suggested);
      this.measuredNothing.set(suggested === null);
      this.scannerKeys = [];
      (event.target as HTMLInputElement).value = '';
      return;
    }
    if ([...event.key].length === 1) this.scannerKeys.push(event.timeStamp);
  }

  protected applySuggestion(): void {
    const ms = this.suggestion();
    if (ms === null) return;
    this.scanGap.set(ms);
    this.suggestion.set(null);
  }

  protected setScanFeedback(on: boolean): void {
    this.settings.set(PRESENTATION.scanFeedback, on);
  }
  protected readonly pinned = computed(
    () => this.companies().find((company) => company.pinned) ?? null,
  );
  private readonly pickModel = viewChild<NgModel>('pickModel');

  constructor() {
    inject(UnsavedChanges).declare(this.passwordTyped);
    void this.passwordRule.read();
  }

  /** The warning's actions land on their own field of the two-step page, never at its top to be pressed again. */
  protected toTwoFactor(to: 'passkey' | 'codes'): void {
    void this.router.navigateByUrl(`/two-factor?to=${to}`);
  }

  ngOnInit(): void {
    void this.company.load();
  }

  /**
   * Changing the password ends every session, this one too, so the person goes to the sign-in page with the new one.
   * Two entries that differ never reach the API, a typo would lock the person out of their own account, nor does a
   * password shorter than the API takes: each is said under its field, which takes the cursor.
   */
  protected async changePassword(): Promise<void> {
    if (this.passwordBusy() || !this.passwordReady()) return;
    await this.passwordRule.read();
    // Pressed again while the rule was read: the first press sends it.
    if (this.passwordBusy()) return;
    this.passwordNewLeft.set(true);
    this.passwordAgainLeft.set(true);
    if (this.passwordNewShort()) {
      this.passwordNewField()?.nativeElement.focus();
      return;
    }
    if (this.passwordAgainDiffers()) {
      this.passwordAgainField()?.nativeElement.focus();
      return;
    }
    this.passwordBusy.set(true);
    this.passwordProblem.set(null);
    const outcome = await this.auth.changePassword(this.passwordCurrent(), this.passwordNew());
    this.passwordBusy.set(false);
    if (outcome === 'changed' || outcome === 'changed_before') {
      this.forgetTyped();
      if (outcome === 'changed') this.feedback.success('account.password.changed');
      else this.feedback.notice('account.password.changed_before');
      await this.router.navigateByUrl('/login');
      return;
    }
    this.passwordProblem.set(outcome);
    const at = this.passwordProblemAt();
    if (at !== null) {
      const fields = {
        current: this.passwordCurrentField,
        new: this.passwordNewField,
        again: this.passwordAgainField,
      };
      fields[at]()?.nativeElement.focus();
    }
  }

  /**
   * Nothing typed here can be saved any more, so leaving asks nothing: the password was changed or the account deleted,
   * and either ended the session.
   */
  protected forgetTyped(): void {
    this.nameForm()?.forget();
    this.emailForm()?.forget();
    this.passwordCurrent.set('');
    this.passwordNew.set('');
    this.passwordAgain.set('');
  }

  /** What is typed in a password field; a refusal of the API it concerns no longer holds once it changes. */
  protected typedPassword(field: 'current' | 'new' | 'again', value: string): void {
    const typed = {
      current: this.passwordCurrent,
      new: this.passwordNew,
      again: this.passwordAgain,
    };
    typed[field].set(value);
    if (this.passwordProblemAt() === field) this.passwordProblem.set(null);
  }

  protected openTab(index: number): void {
    void this.router.navigate([], {
      queryParams: { tab: this.tabs()[index] },
      queryParamsHandling: 'merge',
      replaceUrl: true,
    });
  }

  protected useLanguage(language: string): void {
    void this.language.use(language);
  }

  /**
   * Switched on, every sign-in opens the company worked in now; the list then offers the others. A refused write
   * leaves `pinned()` as it was, so Angular pushes nothing and the toggle would stay where the click put it, reading as
   * saved: it is put back by hand, and the refusal said.
   */
  protected async pinAtSignIn(change: MatSlideToggleChange): Promise<void> {
    if (
      !(await this.company.pinAtSignIn(
        change.checked ? (this.company.current()?.id ?? null) : null,
      ))
    ) {
      change.source.checked = this.pinned() !== null;
      this.sayPinFailed();
    }
  }

  protected async pick(companyId: string): Promise<void> {
    if (!(await this.company.pinAtSignIn(companyId))) {
      // Back on screen only: a write reported as a change would pick again, be refused again, and never stop.
      this.pickModel()?.control.setValue(this.pinned()?.id ?? null, {
        emitEvent: false,
        emitViewToModelChange: false,
      });
      this.sayPinFailed();
    }
  }

  /** A failure an interceptor said in words already leaves no error, and is not said again. */
  private sayPinFailed(): void {
    if (this.company.error() !== null) this.feedback.failure('account.pin_failed');
  }

  /**
   * Keeps a typed key at once, as the other preferences here are kept, or says why not: one the browser, the
   * interface, a screen or a till count answers, or one another of the four already has. The field takes the last
   * character typed and then shows the key actually kept, so it never holds one that does nothing; an emptied field
   * keeps the key it had.
   */
  protected chooseKey(name: ShellShortcut, field: HTMLInputElement): void {
    const key = ([...field.value].at(-1) ?? '').toLowerCase();
    this.keep(name, key);
    field.value = keyName(this.keys()[name]);
  }

  private keep(name: ShellShortcut, key: string): void {
    if (key === '') return;
    const keys = this.keys();
    const refusal: KeyRefusal | null =
      shellKeyRefusal(key) ??
      (SHELL_SHORTCUTS.some((other) => other !== name && keys[other] === key) ? 'taken' : null);
    this.keyRefusals.update((refusals) => ({ ...refusals, [name]: refusal ?? undefined }));
    if (refusal === null) this.settings.set(PRESENTATION.shortcuts, { ...keys, [name]: key });
  }

  /** « Rétablir »: the ruled keys again, C, N, E and /. */
  protected restoreKeys(): void {
    this.keyRefusals.set({});
    this.settings.reset(PRESENTATION.shortcuts);
  }

  protected useDateFormat(value: string): void {
    this.settings.set(PRESENTATION.dateFormat, value as DateFormat);
  }

  protected useNumberFormat(value: string): void {
    this.settings.set(PRESENTATION.numberFormat, value as NumberStyle);
  }

  protected schemeOf(value: string): SchemePreference {
    return value as SchemePreference;
  }

  protected themePresetOf(value: string): ThemePreset {
    return value as ThemePreset;
  }

  protected textSizeOf(value: unknown): TextSize {
    return value as TextSize;
  }

  protected densityOf(value: string): Density {
    return value as Density;
  }
}
