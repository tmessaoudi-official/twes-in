// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  inject,
  input,
  signal,
} from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { SignedOutLayout } from '../auth/signed-out-layout';
import { PasswordResetFacade } from './password-reset-facade';
import { revealInvalid } from '../shared/form/reveal-invalid';
import { PasswordToggle } from '../shared/form/password-toggle';
import { heldToPasswordRule } from '../shared/password/password-rule';
import { SpentBudget } from '../shared/errors/spent-budget';
import { TypedFirst } from '../shared/a11y/typed-first';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { SaidOf } from '../shared/form/refused/said-of';

/**
 * The page a reset link opens, logged out: the new password, twice. Two entries that differ never reach the API, since a
 * typo would lock the person out of their own account. Choosing it starts no session: the page ends by offering sign-in.
 */
@Component({
  selector: 'app-reset-password-page',
  imports: [
    RefusalPipe,
    TypedFirst,
    PasswordToggle,
    SignedOutLayout,
    ReactiveFormsModule,
    RouterLink,
    MatFormFieldModule,
    MatInputModule,
    MatButtonModule,
    TranslatePipe,
    SaidOf,
  ],
  templateUrl: './reset-password-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ResetPasswordPage {
  /** Bound from the route parameter by withComponentInputBinding(). */
  readonly token = input('');

  /** When a spent budget may be tried again, for a refusal's `retry`. */
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  protected readonly budget = inject(SpentBudget);
  private readonly reset = inject(PasswordResetFacade);

  constructor() {
    this.reset.forget();
  }

  protected readonly busy = this.reset.busy;
  protected readonly error = this.reset.error;
  protected readonly done = signal(false);
  protected readonly mismatch = signal(false);
  protected readonly form = new FormGroup({
    password: new FormControl('', {
      nonNullable: true,
      validators: [Validators.required],
    }),
    again: new FormControl('', { nonNullable: true, validators: [Validators.required] }),
  });
  /** The shortest password the API takes, said in the hint and the refusal once read. */
  protected readonly passwordMin = heldToPasswordRule(this.form.controls.password);

  protected async submit(): Promise<void> {
    if (this.busy() || revealInvalid(this.form, this.host)) return;
    const { password, again } = this.form.getRawValue();
    this.mismatch.set(password !== again);
    if (password !== again) return;
    // answer-order: one request at a time, the form closed while it is on its way.
    this.done.set(await this.reset.reset(this.token(), password));
  }
}
