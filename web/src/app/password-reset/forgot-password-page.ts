// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, ElementRef, inject } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { WebParameters } from '../shared/build/web-parameters';
import { DurationPipe } from '../shared/i18n/duration-pipe';
import { SignedOutLayout } from '../auth/signed-out-layout';
import { LanguageFacade } from '../shared/i18n/language-facade';
import { PasswordResetFacade } from './password-reset-facade';
import { revealInvalid } from '../shared/form/reveal-invalid';
import { onTypedText, typedText } from '../shared/form/typed-text';
import { SpentBudget } from '../shared/errors/spent-budget';
import { TypedFirst } from '../shared/a11y/typed-first';
import { RefusalPipe } from '../shared/errors/refusal-pipe';

/**
 * The first step of getting back into an account: an address, and a mailed link. What the page says afterwards is the
 * same whether or not the address has an account, because the API answers the same, and saying otherwise would tell
 * anybody who types an address whether it is registered.
 */
@Component({
  selector: 'app-forgot-password-page',
  imports: [
    RefusalPipe,
    TypedFirst,
    SignedOutLayout,
    ReactiveFormsModule,
    RouterLink,
    MatFormFieldModule,
    MatInputModule,
    MatButtonModule,
    TranslatePipe,
    DurationPipe,
  ],
  templateUrl: './forgot-password-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ForgotPasswordPage {
  /** When a spent budget may be tried again, for a refusal's `retry`. */
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  protected readonly budget = inject(SpentBudget);
  /** The operator's durations this screen states, never a fixed hour. */
  protected readonly parameters = inject(WebParameters);
  private readonly reset = inject(PasswordResetFacade);
  private readonly language = inject(LanguageFacade);

  constructor() {
    this.reset.forget();
  }

  protected readonly requested = this.reset.requested;
  protected readonly busy = this.reset.busy;
  protected readonly error = this.reset.error;
  protected readonly form = new FormGroup({
    email: new FormControl('', {
      nonNullable: true,
      validators: [onTypedText(Validators.required), onTypedText(Validators.email)],
    }),
  });

  protected async submit(): Promise<void> {
    if (this.busy() || revealInvalid(this.form, this.host)) return;
    // The mail is written in the language the person is reading this page in.
    await this.reset.request(typedText(this.form.controls.email.value), this.language.current());
  }
}
