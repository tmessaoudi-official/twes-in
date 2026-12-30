// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  inject,
  type OnInit,
  signal,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { saidAlready } from '../shared/errors/said-already';
import { SpentBudget } from '../shared/errors/spent-budget';
import {
  type ReadFailure,
  readFailureOf,
  refusalKey,
  type UnknownRefusal,
} from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';
import { Feedback } from '../shared/feedback/feedback';
import { ReadFailed } from '../shared/feedback/read-failed';
import { EMAIL_MAX, emailTaken, emailTypo } from '../shared/form/email-rule';
import type { FieldError } from '../shared/form/form-builder';
import { lengthSaid } from '../shared/form/length-said';
import { RefusedField } from '../shared/form/refused-field';
import { typedText } from '../shared/form/typed-text';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { FormatFacade } from '../shared/i18n/format-facade';
import { StepUp } from '../shared/step-up/step-up';
import {
  AccountEmailApi,
  type AccountEmailError,
  AccountEmailRefused,
  type WaitingEmail,
} from './account-email-api';

type Problem = AccountEmailError | UnknownRefusal;

/** What the address itself must change before it is sent again; anything else is answered by sending it again. */
const OF_THE_ADDRESS: readonly Problem[] = ['invalid_email', 'unchanged', 'email_taken'];

/**
 * « Votre adresse e-mail »: the address the account signs in with, changed by the person themselves once the code
 * mailed to the new address is typed back here, so an address mistyped or not theirs is never put in force. Until then
 * the old one signs in, and the change can be taken back or asked again.
 */
@Component({
  selector: 'app-account-email',
  imports: [
    MatButtonModule,
    MatFormFieldModule,
    MatInputModule,
    ReadFailed,
    RefusedField,
    TranslatePipe,
  ],
  templateUrl: './account-email.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AccountEmail implements OnInit {
  private readonly api = inject(AccountEmailApi);
  private readonly auth = inject(AuthFacade);
  private readonly budget = inject(SpentBudget);
  private readonly feedback = inject(Feedback);
  private readonly format = inject(FormatFacade);
  private readonly stepUp = inject(StepUp);

  protected readonly current = computed(() => this.auth.me()?.user.email ?? '');
  private readonly asked = signal<WaitingEmail | null>(null);
  /** What waits for its code; one another tab confirmed is in force, and waits no more. */
  protected readonly waiting = computed(() => {
    const asked = this.asked();
    return asked === null || asked.email === this.current() ? null : asked;
  });
  protected readonly until = computed(() => {
    const waiting = this.waiting();
    return waiting === null ? '' : this.format.time(waiting.expiresAt);
  });
  protected readonly read = signal<'reading' | 'read' | 'failed'>('reading');
  /** Why what waits could not be read, named beside the sentence saying it was not. */
  protected readonly unread = signal<ReadFailure | null>(null);
  protected readonly busy = signal(false);

  protected readonly email = signal('');
  protected readonly code = signal('');
  private readonly refusedEmail = signal<Problem | null>(null);
  private readonly refusedCode = signal<Problem | null>(null);

  /** The address a slip of a key most likely meant, offered under the field and never written into it. */
  protected readonly typo = computed(() => emailTypo(this.email()));
  protected readonly emailSaid = computed<FieldError | null>(
    () => lengthSaid(typedText(this.email()), EMAIL_MAX) ?? this.worded(this.refusedEmail()),
  );
  /** Whether the address now written would be refused again as it is, which holds the button that sends it. */
  protected readonly emailWrong = computed(() => {
    const refused = this.refusedEmail();
    return (
      lengthSaid(typedText(this.email()), EMAIL_MAX) !== null ||
      (refused !== null && OF_THE_ADDRESS.includes(refused))
    );
  });
  protected readonly codeSaid = computed<FieldError | null>(() => this.worded(this.refusedCode()));

  constructor() {
    inject(UnsavedChanges).declare(
      computed(() => (typedText(this.email()) === '' && typedText(this.code()) === '' ? 0 : 1)),
    );
  }

  ngOnInit(): void {
    void this.load();
  }

  protected async load(): Promise<void> {
    this.read.set('reading');
    try {
      // answer-order: read before any form is shown, so nothing is asked or confirmed while it is on its way.
      this.asked.set(await this.api.waiting());
      this.read.set('read');
    } catch (error) {
      this.unread.set(
        error instanceof AccountEmailRefused ? readFailureOf(error.code) : failureOf(error),
      );
      this.read.set('failed');
    }
  }

  protected typeEmail(value: string): void {
    this.email.set(value);
    this.refusedEmail.set(null);
  }

  protected typeCode(value: string): void {
    this.code.set(value);
    this.refusedCode.set(null);
  }

  /** Nothing typed is left to send; a change already waiting still waits. */
  forget(): void {
    this.typeEmail('');
    this.typeCode('');
  }

  protected async ask(): Promise<void> {
    const email = typedText(this.email());
    if (this.busy() || email === '') return;
    if (!emailTaken(email)) {
      this.refusedEmail.set('invalid_email');
      return;
    }
    await this.mailTo(email, this.refusedEmail);
  }

  /** Another code to the same address, the one before then void. */
  protected async askAgain(): Promise<void> {
    const waiting = this.waiting();
    if (this.busy() || waiting === null) return;
    await this.mailTo(waiting.email, this.refusedCode);
  }

  protected async confirm(): Promise<void> {
    const waiting = this.waiting();
    const code = this.code().replace(/\s/g, '');
    if (this.busy() || waiting === null || code === '') return;
    await this.attempt(async () => {
      await this.api.confirm(code);
      // The code puts in force the address asked for last, on another device maybe: the session read again names it.
      const before = this.current();
      await this.auth.refresh();
      if (this.current() === before) this.auth.accountCorrected({ email: waiting.email });
      this.asked.set(null);
      this.forget();
      this.feedback.success('account.email.changed', { email: this.current() });
    }, this.refusedCode);
    const refused = this.refusedCode();
    if (refused !== 'email_change_over' && refused !== 'email_taken') return;
    // Nothing waits any more: back to the address, still written, with why beside it.
    this.asked.set(null);
    this.forget();
    this.email.set(waiting.email);
    this.refusedEmail.set(refused);
  }

  protected async takeBack(): Promise<void> {
    if (this.busy()) return;
    await this.attempt(async () => {
      await this.api.takeBack();
      this.asked.set(null);
      this.forget();
      this.feedback.success('account.email.taken_back');
    }, this.refusedCode);
  }

  private async mailTo(email: string, refused: typeof this.refusedEmail): Promise<void> {
    await this.attempt(async () => {
      const waiting = await this.stepUp.retrying(
        () => this.api.ask(email),
        (error) => error instanceof AccountEmailRefused && error.code === 'step_up_required',
        'account.email.step_up',
      );
      this.asked.set(waiting);
      this.forget();
      this.feedback.success('account.email.sent', { email });
    }, refused);
  }

  private async attempt(
    run: () => Promise<void>,
    refused: typeof this.refusedEmail,
  ): Promise<void> {
    this.busy.set(true);
    refused.set(null);
    try {
      await run();
    } catch (error) {
      if (saidAlready(error)) return;
      refused.set(error instanceof AccountEmailRefused ? error.code : failureOf(error));
    } finally {
      this.busy.set(false);
    }
  }

  private worded(code: Problem | null): FieldError | null {
    if (code === null) return null;
    const { key, params } = refusalKey('account.email.problems', code);
    return { key, params: { ...params, retry: this.budget.retry() } };
  }
}
