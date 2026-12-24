// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  ElementRef,
  inject,
  OnInit,
} from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { WebParameters } from '../shared/build/web-parameters';
import { DurationPipe } from '../shared/i18n/duration-pipe';
import { LanguageFacade } from '../shared/i18n/language-facade';
import { ReadFailed } from '../shared/feedback/read-failed';
import { SignupFacade } from './signup-facade';
import { revealInvalid } from '../shared/form/reveal-invalid';
import { EMAIL_MAX, emailRule, emailTypo } from '../shared/form/email-rule';
import { lengthSaid } from '../shared/form/length-said';
import { SignedOutLayout } from '../auth/signed-out-layout';
import { onTypedText, typedText } from '../shared/form/typed-text';
import { SpentBudget } from '../shared/errors/spent-budget';
import { TypedFirst } from '../shared/a11y/typed-first';
import { RefusalPipe } from '../shared/errors/refusal-pipe';

/**
 * The first step of signup: an address, and a mailed link. What the page says afterwards is the same whether or not the
 * address already has an account, because the API answers the same, and saying otherwise would tell anybody who types
 * an address whether it is registered.
 */
@Component({
  selector: 'app-signup-page',
  imports: [
    ReadFailed,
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
  templateUrl: './signup-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SignupPage implements OnInit {
  /** When a spent budget may be tried again, for a refusal's `retry`. */
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  protected readonly budget = inject(SpentBudget);
  /** The operator's durations this screen states, never a fixed hour. */
  protected readonly parameters = inject(WebParameters);
  private readonly signup = inject(SignupFacade);
  private readonly language = inject(LanguageFacade);

  protected readonly availability = this.signup.availability;
  protected readonly unread = this.signup.availabilityUnread;
  protected readonly requested = this.signup.requested;
  protected readonly busy = this.signup.busy;
  protected readonly error = this.signup.error;
  protected readonly form = new FormGroup({
    email: new FormControl('', {
      nonNullable: true,
      validators: [onTypedText(Validators.required), emailRule],
    }),
  });
  private readonly typedEmail = toSignal(this.form.controls.email.valueChanges, {
    initialValue: this.form.controls.email.value,
  });
  /** The address a slip of a key most likely meant, offered under the field and never written into it. */
  protected readonly typo = computed(() => emailTypo(this.typedEmail()));
  /** An address past what any address may be is said with its count, before « invalid », which it also is. */
  protected readonly emailTooLong = computed(() =>
    lengthSaid(typedText(this.typedEmail()), EMAIL_MAX),
  );

  async ngOnInit(): Promise<void> {
    this.signup.forget();
    await this.signup.loadAvailability();
  }

  /** « Réessayer »: whether signup is open, read again. */
  protected readAgain(): void {
    void this.signup.loadAvailability();
  }

  protected async submit(): Promise<void> {
    if (this.busy() || revealInvalid(this.form, this.host)) return;
    // The mail is written in the language the person is reading this page in.
    await this.signup.request(typedText(this.form.controls.email.value), this.language.current());
  }
}
