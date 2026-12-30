// SPDX-License-Identifier: AGPL-3.0-or-later

import { Location } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  ElementRef,
  inject,
  Injector,
  input,
  signal,
} from '@angular/core';
import {
  FormControl,
  FormGroup,
  type FormGroupDirective,
  ReactiveFormsModule,
  Validators,
} from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { Router } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { AuthFacade } from './auth-facade';
import type { LoginError, PasskeySummary, TotpEnrolment } from './auth-types';
import { PasskeyClient } from './passkey-client';
import type { ActionConfirm } from '../shared/actions/screen-action';
import { QrCode } from '../shared/qr/qr-code';
import { ConfirmDialog } from '../shared/ui/confirm-dialog';
import { LatestRequest } from '../shared/feedback/request-state';
import { StepUp } from '../shared/step-up/step-up';
import { SignedOutLayout } from './signed-out-layout';
import { MfaLockout, workingPasskeys } from './mfa-lockout';
import { revealInvalid } from '../shared/form/reveal-invalid';
import { lengthSaidOf } from '../shared/form/length-said';
import { Feedback } from '../shared/feedback/feedback';
import { ReadFailed } from '../shared/feedback/read-failed';
import { typedCode } from '../shared/form/typed-code';
import { SpentBudget } from '../shared/errors/spent-budget';
import { onTypedText, typedText } from '../shared/form/typed-text';
import { TypedFirst } from '../shared/a11y/typed-first';
import {
  type ReadFailure,
  readFailureOf,
  refusalKey,
  type UnknownRefusal,
} from '../shared/errors/unknown-refusal';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { LiveChanges } from '../shared/realtime/live-changes';
import { keepConnected } from '../notifications/live-connection';
import { onceDrawn } from '../shared/a11y/once-drawn';

/**
 * Two-step verification for the signed-in account: an authenticator app, passkeys, and the recovery codes behind both.
 *
 * Outside the shell on purpose: an account a company requires to enrol is refused by every other endpoint until
 * it has, so the shell could not even load. An account with no factor at all starts an authenticator enrolment on
 * arrival, which changes nothing until a code confirms it, and may add a passkey instead.
 */
@Component({
  selector: 'app-two-factor-page',
  imports: [
    ReadFailed,
    RefusalPipe,
    TypedFirst,
    SignedOutLayout,
    ReactiveFormsModule,
    MatFormFieldModule,
    MatInputModule,
    MatButtonModule,
    TranslatePipe,
    QrCode,
    MfaLockout,
  ],
  templateUrl: './two-factor-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class TwoFactorPage {
  /** What Mon compte's warning opened the page for (`?to=passkey`, `?to=codes`). */
  readonly to = input<string>();
  private readonly auth = inject(AuthFacade);
  /** When a spent budget may be tried again, which its refusal says. */
  protected readonly budget = inject(SpentBudget);
  private readonly router = inject(Router);
  private readonly location = inject(Location);
  private readonly stepUp = inject(StepUp);
  private readonly dialog = inject(MatDialog);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private readonly feedback = inject(Feedback);
  private readonly injector = inject(Injector);

  /**
   * The account must carry a second factor: an operator's, or a member's of any company requiring one. Read live, so a
   * requirement switched on or off elsewhere withdraws or offers the authenticator's removal at once.
   * session-followed: the page hears itself what is said of the session (`heardElsewhere`), standing outside the shell,
   * which hears it for every other page.
   */
  protected readonly required = computed(() => this.auth.me()?.mfa.required === true);
  /** Any factor in force; read live, so a passkey added on this page counts at once. */
  protected readonly enrolled = computed(() => this.auth.me()?.mfa.enrolled === true);
  /** Replacing the recovery codes takes an authenticator code, so only an account with one is offered it. */
  protected readonly totp = computed(() => this.auth.me()?.mfa.totp === true);
  private readonly passkeyClient = inject(PasskeyClient);
  /** A passkey offered only where this browser, at this address, can use one. */
  protected readonly passkeysSupported = computed(() => this.passkeyClient.supported());
  /** The addresses the installation's passkeys work at, when this page's is none of them. */
  protected readonly passkeysElsewhere = computed(() => this.passkeyClient.elsewhere());
  /** The installation's other addresses: a passkey added here works at none of those. */
  protected readonly passkeyAddresses = computed(() => this.passkeyClient.otherAddresses());
  /** What the lock-out warning reads: the factors as the session holds them, a code spent or a passkey added at once. */
  protected readonly mfa = computed(() => this.auth.me()?.mfa ?? null);
  protected readonly enrolment = signal<TotpEnrolment | null>(null);
  protected readonly recoveryCodes = signal<string[] | null>(null);
  protected readonly error = signal<LoginError | UnknownRefusal | null>(null);
  /** The set-up is being asked for; and it was asked for in vain, so it is offered again. */
  protected readonly starting = signal(false);
  protected readonly notStarted = signal(false);
  protected readonly passkeys = signal<PasskeySummary[]>([]);
  /** Whether the list was read: until then the page says nothing of having none, and a failed read says itself. */
  protected readonly passkeysKnown = signal(false);
  private readonly passkeyReads = new LatestRequest();
  protected readonly passkeysUnread = signal<ReadFailure | null>(null);
  protected readonly passkeyError = signal<LoginError | UnknownRefusal | null>(null);
  /** Said under its own button, so a refused removal never reads as the recovery codes' form failing. */
  protected readonly removeError = signal<LoginError | UnknownRefusal | null>(null);
  /**
   * A new app's secret waiting beside the authenticator in force, which keeps signing in until a code from the new app
   * confirms it: the way to change phones without ever holding no factor, the only one for an account whose last
   * factor it is.
   */
  protected readonly replacement = signal<TotpEnrolment | null>(null);
  protected readonly replaceError = signal<LoginError | UnknownRefusal | null>(null);
  protected readonly replaceForm = new FormGroup({
    code: new FormControl('', { nonNullable: true, validators: [Validators.required] }),
  });
  /** The act under way: it holds every button back, and is said only on the one that was pressed. */
  protected readonly acting = signal<FactorAct | null>(null);
  protected readonly submitting = computed(() => this.acting() !== null);
  /**
   * The sign-in with a passkey alone, offered where the installation allows it, and shown to an account that has it on
   * wherever it is, so it can always be switched off. It takes the authenticator beside a passkey that works here, which the API checks.
   */
  protected readonly passkeySignIn = computed(() => {
    const status = this.mfa();
    if (status === null || (!status.passkeySignInAllowed && !status.passkeySignIn)) return null;
    const ready = status.totp && workingPasskeys(status) > 0;

    return { on: status.passkeySignIn, ready, works: ready && status.passkeySignInAllowed };
  });
  protected readonly signInError = signal<LoginError | UnknownRefusal | null>(null);
  protected readonly form = new FormGroup({
    code: new FormControl('', { nonNullable: true, validators: [Validators.required] }),
  });
  /** For an account with an authenticator: a current code buys a new set of recovery codes. */
  protected readonly regenerateForm = new FormGroup({
    code: new FormControl('', { nonNullable: true, validators: [Validators.required] }),
  });
  protected readonly lengthSaidOf = lengthSaidOf;
  protected readonly passkeyForm = new FormGroup({
    name: new FormControl('', {
      nonNullable: true,
      validators: [onTypedText(Validators.required), Validators.maxLength(80)],
    }),
  });
  /** The secret in groups of four, which is how people copy a key by hand. */
  protected readonly groupedSecret = computed(() => grouped(this.enrolment()?.secret));
  protected readonly groupedReplacementSecret = computed(() => grouped(this.replacement()?.secret));

  constructor() {
    keepConnected({ centre: false });
    const live = inject(LiveChanges);
    const destroyRef = inject(DestroyRef);
    live.on(['session'], () => void this.heardElsewhere(), destroyRef);
    live.onReconnected(() => void this.heardElsewhere(), destroyRef);
    if (!this.enrolled()) {
      void this.begin();
    }
    // Once the passkeys are read, read or not, the « Nouveaux codes » of a passkey-only account is on the page.
    void this.loadPasskeys().then(() => this.land());
  }

  /**
   * The person changed their factors on another device, or a company its requirement: the session says which are in
   * force and the list which passkeys. With none left, setting one up is offered, never started unasked.
   */
  private async heardElsewhere(): Promise<void> {
    await this.auth.checkSession();
    if (this.auth.me() === null) return;
    if (!this.enrolled() && this.enrolment() === null) this.notStarted.set(true);
    await this.loadPasskeys();
  }

  /**
   * Opened from Mon compte's warning: the cursor goes where its action is done. Nothing is done for the person, a
   * passkey's prompt least of all, which a page should never open unasked.
   */
  private land(): void {
    onceDrawn(this.injector, () => {
      const to = this.to();
      if (to === 'passkey') {
        this.toPasskeyName();
      } else if (to === 'codes') {
        this.focus(
          this.totp() ? 'two-factor-regenerate-code-input' : 'two-factor-passkey-recovery',
        );
      }
    });
  }

  /** Several of these forms stand on the page at once: the cursor stays in the one that was sent. */
  private wrong(form: FormGroup, testId: string): boolean {
    const sent = this.host.querySelector<HTMLElement>(`[data-testid="${testId}"]`);
    return revealInvalid(form, sent ?? this.host);
  }

  protected async confirm(): Promise<void> {
    if (this.submitting() || this.wrong(this.form, 'two-factor-form')) return;
    this.acting.set('confirm');
    this.error.set(null);
    const outcome = await this.auth.confirmTotpEnrolment(typedCode(this.form.controls.code.value));
    this.acting.set(null);
    this.form.reset();
    if (outcome.ok) {
      this.recoveryCodes.set(outcome.recoveryCodes);
    } else {
      this.error.set(outcome.error);
      // The code was emptied: it is typed again there, without a click first.
      this.focus('two-factor-code-input');
    }
  }

  protected async regenerate(): Promise<void> {
    if (this.submitting() || this.wrong(this.regenerateForm, 'two-factor-regenerate-form')) return;
    this.acting.set('regenerate');
    this.error.set(null);
    const outcome = await this.auth.regenerateRecoveryCodes(
      typedCode(this.regenerateForm.controls.code.value),
    );
    this.acting.set(null);
    this.regenerateForm.reset();
    if (outcome.ok) {
      this.recoveryCodes.set(outcome.recoveryCodes);
    } else {
      this.error.set(outcome.error);
      this.focus('two-factor-regenerate-code-input');
    }
  }

  /** For an account with a passkey: using it buys a new set of recovery codes, no authenticator code needed. */
  protected async regenerateWithPasskey(): Promise<void> {
    if (this.submitting()) {
      return;
    }
    this.acting.set('passkey_codes');
    this.passkeyError.set(null);
    const outcome = await this.auth.regenerateRecoveryCodesWithPasskey();
    this.acting.set(null);
    if (outcome.ok) {
      this.recoveryCodes.set(outcome.recoveryCodes);
    } else {
      this.passkeyError.set(outcome.error);
    }
  }

  /** For an account whose factors are passkeys only: an authenticator app is offered, never started unasked. */
  protected async startAuthenticator(): Promise<void> {
    await this.begin();
  }

  protected async addPasskey(entry: FormGroupDirective): Promise<void> {
    if (this.submitting() || this.wrong(this.passkeyForm, 'two-factor-passkey-form')) return;
    this.acting.set('passkey_add');
    this.passkeyError.set(null);
    const name = typedText(this.passkeyForm.controls.name.value);
    const outcome = await this.proven(() => this.auth.addPasskey(name));
    this.acting.set(null);
    if (!outcome.ok) {
      // The name stays, so trying again after a cancelled prompt is one click; a declined proof changed nothing to say.
      this.passkeyError.set(outcome.error === 'step_up_required' ? null : outcome.error);
      return;
    }
    if (this.passkeysKnown()) this.passkeys.update((list) => [...list, outcome.passkey]);
    else void this.loadPasskeys();
    // The form stays for another key: its submission is forgotten too, or the emptied name would read as an error.
    entry.resetForm();
    if (outcome.recoveryCodes.length > 0) {
      this.recoveryCodes.set(outcome.recoveryCodes);
    } else {
      this.feedback.success('auth.two_factor.passkey_added', { name: outcome.passkey.name });
    }
  }

  /** Switched on, a fresh proof of who is at the screen comes first; the outcome is a toast, the state its line. */
  protected async switchPasskeySignIn(enabled: boolean): Promise<void> {
    if (this.submitting()) {
      return;
    }
    this.acting.set('passkey_sign_in');
    this.signInError.set(null);
    const outcome = await this.proven(() => this.auth.switchPasskeySignIn(enabled));
    this.acting.set(null);
    if (outcome.ok) {
      this.feedback.success(
        enabled
          ? 'auth.two_factor.passkey_sign_in.on_done'
          : 'auth.two_factor.passkey_sign_in.off_done',
      );
    } else if (outcome.error !== 'step_up_required') {
      this.signInError.set(outcome.error);
    }
  }

  /** The switch's own refusals are worded beside it; any other is the sign-in's. */
  protected signInErrorSaid(code: LoginError | UnknownRefusal): {
    key: string;
    params: Record<string, string>;
  } {
    return typeof code === 'string' && code.startsWith('passkey_sign_in_')
      ? { key: `auth.two_factor.passkey_sign_in.refused.${code}`, params: {} }
      : refusalKey('auth.errors', code);
  }

  /** A phone lost or replaced: its authenticator goes, and another is set up as the first was. */
  protected async removeAuthenticator(): Promise<void> {
    if (this.submitting()) {
      return;
    }
    const sure = await this.confirmed({
      kind: 'definitif',
      title: 'auth.two_factor.app_remove_title',
      message: this.lastFactor()
        ? 'auth.two_factor.app_remove_last_message'
        : 'auth.two_factor.app_remove_message',
      confirmLabel: 'auth.two_factor.app_remove',
      keepLabel: 'auth.two_factor.keep',
    });
    if (!sure) {
      return;
    }
    this.acting.set('app_remove');
    this.removeError.set(null);
    const outcome = await this.proven(() => this.auth.removeAuthenticator());
    this.acting.set(null);
    if (outcome.ok) {
      this.regenerateForm.reset();
      if (!this.enrolled()) {
        this.feedback.success('auth.two_factor.check_off_done');
        await this.begin();
      } else {
        this.feedback.success('auth.two_factor.app_removed');
      }
    } else if (outcome.error !== 'step_up_required') {
      this.removeError.set(outcome.error);
    }
  }

  /** A phone changed or lost: the new app's secret is shown, and the one in force keeps working until it is confirmed. */
  protected async startReplacement(): Promise<void> {
    if (this.submitting()) {
      return;
    }
    this.acting.set('replace_start');
    this.replaceError.set(null);
    const outcome = await this.proven(() => this.auth.beginTotpReplacement());
    this.acting.set(null);
    if (outcome.ok) {
      this.replaceForm.reset();
      this.replacement.set(outcome.enrolment);
    } else if (outcome.error !== 'step_up_required') {
      this.replaceError.set(outcome.error);
    }
  }

  protected async confirmReplacement(): Promise<void> {
    if (this.submitting() || this.wrong(this.replaceForm, 'two-factor-replace-form')) return;
    this.acting.set('replace');
    this.replaceError.set(null);
    const outcome = await this.auth.confirmTotpReplacement(
      typedCode(this.replaceForm.controls.code.value),
    );
    this.acting.set(null);
    this.replaceForm.reset();
    if (outcome.ok) {
      this.replacement.set(null);
      this.recoveryCodes.set(outcome.recoveryCodes);
    } else {
      this.replaceError.set(outcome.error);
      this.focus('two-factor-replace-code-input');
    }
  }

  /** Not set up after all: the app in force stays, and the waiting secret is simply never confirmed. */
  protected cancelReplacement(): void {
    this.replacement.set(null);
    this.replaceError.set(null);
    this.replaceForm.reset();
  }

  protected async removePasskey(passkey: PasskeySummary): Promise<void> {
    if (this.submitting()) {
      return;
    }
    const sure = await this.confirmed({
      kind: 'definitif',
      title: 'auth.two_factor.passkey_remove_title',
      message: this.lastFactor()
        ? 'auth.two_factor.passkey_remove_last_message'
        : 'auth.two_factor.passkey_remove_message',
      messageParams: { name: passkey.name },
      confirmLabel: 'auth.two_factor.passkey_remove',
      keepLabel: 'auth.two_factor.keep',
    });
    if (!sure) {
      return;
    }
    this.acting.set('passkey_remove');
    this.passkeyError.set(null);
    const outcome = await this.proven(() => this.auth.removePasskey(passkey));
    this.acting.set(null);
    if (outcome.ok) {
      this.passkeys.update((list) => list.filter((item) => item.id !== passkey.id));
      // That was the last factor: the page is back where an account with none starts.
      if (!this.enrolled()) {
        this.feedback.success('auth.two_factor.check_off_done');
        await this.begin();
      } else {
        this.feedback.success('auth.two_factor.passkey_removed', { name: passkey.name });
      }
    } else if (outcome.error !== 'step_up_required') {
      this.passkeyError.set(outcome.error);
    }
  }

  /**
   * The one factor of an account nothing requires the check of: removing it turns the check off, which its question
   * says. Where a company requires it, the API refuses that removal and says why.
   */
  private lastFactor(): boolean {
    const status = this.mfa();
    return status !== null && !status.required && (status.totp ? 1 : 0) + status.passkeys === 1;
  }

  /** The warning's « Ajouter une clé d'accès »: the cursor goes to the name a new passkey is given, on this page. */
  protected toPasskeyName(): void {
    this.focus('two-factor-passkey-name-input');
  }

  /**
   * The warning's « Nouveaux codes de secours »: with an authenticator, the cursor goes to the code that buys them;
   * with passkeys only, the passkey is asked for at once, as the passkey section's own button does.
   */
  protected async renewCodes(): Promise<void> {
    if (this.totp()) {
      this.focus('two-factor-regenerate-code-input');
    } else {
      await this.regenerateWithPasskey();
    }
  }

  protected async continue(): Promise<void> {
    await this.router.navigateByUrl('/');
  }

  /**
   * An account nothing requires to use the check came here by choice, from Mon compte, the account menu or a company's
   * security page, and leaves unchanged the way it came; opened first, it lands where the check is managed.
   */
  protected later(): void {
    if (this.router.lastSuccessfulNavigation()?.previousNavigation) {
      this.location.back();
    } else {
      void this.router.navigateByUrl('/account?tab=security');
    }
  }

  protected async signOut(): Promise<void> {
    if (await this.auth.logout()) await this.router.navigateByUrl('/login');
  }

  private focus(id: string): void {
    const field = this.host.querySelector<HTMLElement>(`#${id}`);
    // Optional, as in the command palette: jsdom has none.
    field?.scrollIntoView?.({ block: 'center' });
    field?.focus();
  }

  private async begin(): Promise<void> {
    if (this.starting()) {
      return;
    }
    this.starting.set(true);
    this.error.set(null);
    const outcome = await this.proven(() => this.auth.beginTotpEnrolment());
    this.starting.set(false);
    if (outcome.ok) {
      this.enrolment.set(outcome.enrolment);
      return;
    }
    this.notStarted.set(true);
    // A declined proof changed nothing to say.
    if (outcome.error !== 'step_up_required') this.error.set(outcome.error);
  }

  /**
   * A removed factor cannot be put back, only set up again, so the removal says so before it runs (docs/SPEC.md § 7,
   * 2026-09-26 23:04): asked first, then the proof of who is at the screen.
   */
  private async confirmed(data: ActionConfirm): Promise<boolean> {
    const answer = await firstValueFrom(
      this.dialog
        .open<ConfirmDialog, ActionConfirm, boolean>(ConfirmDialog, { data, autoFocus: 'dialog' })
        .afterClosed(),
    );
    return answer === true;
  }

  /**
   * Adding or removing a factor waits for a fresh proof of who is at the screen, which the API asks for: the proof is
   * requested once and the change tried again; declined, the API's refusal comes back and nothing changed.
   */
  private async proven<
    T extends { ok: true } | { ok: false; error: LoginError | UnknownRefusal | null },
  >(attempt: () => Promise<T>): Promise<T> {
    const first = await attempt();
    if (first.ok || first.error !== 'step_up_required') return first;
    return (await this.stepUp.request('step_up.intro_factors')) ? attempt() : first;
  }

  private async loadPasskeys(): Promise<void> {
    const latest = this.passkeyReads.next();
    const outcome = await this.auth.listPasskeys();
    // A read overtaken by a later one says nothing: it would put back a passkey added or removed since.
    if (!latest()) return;
    this.passkeysUnread.set(outcome.ok ? null : (readFailureOf(outcome.error) ?? 'network'));
    if (outcome.ok) {
      this.passkeys.set(outcome.passkeys);
      this.passkeysKnown.set(true);
    }
  }

  /** Read as on opening, what the page was opened for (`land`) included. */
  protected async readPasskeysAgain(): Promise<void> {
    await this.loadPasskeys();
    if (this.passkeysUnread() === null) this.land();
  }
}

/** What the page can be doing, one act at a time. */
type FactorAct =
  | 'confirm'
  | 'regenerate'
  | 'passkey_codes'
  | 'passkey_add'
  | 'passkey_remove'
  | 'passkey_sign_in'
  | 'app_remove'
  | 'replace_start'
  | 'replace';

/** A secret in groups of four, which is how people copy a key by hand. */
function grouped(secret: string | undefined): string {
  return secret?.match(/.{1,4}/g)?.join(' ') ?? '';
}
