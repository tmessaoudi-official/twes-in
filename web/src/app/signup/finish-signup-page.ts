// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  ElementRef,
  inject,
  input,
  OnInit,
} from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { RouterLink } from '@angular/router';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { revealInvalid } from '../shared/form/reveal-invalid';
import { FormStep } from '../shared/form/form-step';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { Select } from '../shared/form/select';
import { countriesNamed } from '../shared/i18n/country-names';
import { LanguageFacade } from '../shared/i18n/language-facade';
import { SignupFacade } from './signup-facade';
import { SignedOutLayout } from '../auth/signed-out-layout';
import { PasswordToggle } from '../shared/form/password-toggle';
import { heldToPasswordRule } from '../shared/password/password-rule';
import { onTypedText, typedText } from '../shared/form/typed-text';
import { SpentBudget } from '../shared/errors/spent-budget';
import { ReadFailed } from '../shared/feedback/read-failed';
import { TypedFirst } from '../shared/a11y/typed-first';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { lengthSaidOf } from '../shared/form/length-said';
import { SaidOf } from '../shared/form/refused/said-of';

/**
 * The page a signup link opens, logged out: the account, and the company it will own. Finishing starts no session,
 * so the page ends by saying whether the company waits for an operator's approval and offering the sign-in page.
 */
@Component({
  selector: 'app-finish-signup-page',
  imports: [
    RefusalPipe,
    TypedFirst,
    ReadFailed,
    PasswordToggle,
    SignedOutLayout,
    ReactiveFormsModule,
    RouterLink,
    MatFormFieldModule,
    MatInputModule,
    Select,
    MatButtonModule,
    TranslatePipe,
    SaidOf,
  ],
  templateUrl: './finish-signup-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class FinishSignupPage implements OnInit {
  /** Bound from the route parameter by withComponentInputBinding(). */
  readonly token = input('');

  /** When a spent budget may be tried again, for a refusal's `retry`. */
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  protected readonly budget = inject(SpentBudget);
  private readonly signup = inject(SignupFacade);
  private readonly language = inject(LanguageFacade);

  protected readonly linkEmail = this.signup.linkEmail;
  protected readonly completed = this.signup.completed;
  protected readonly busy = this.signup.busy;
  protected readonly error = this.signup.error;
  /** What the API refused, said under each field it names, a refusal no field takes on the form's own line. */
  protected readonly step = new FormStep(inject(TranslateService), inject(RefusalFigures));
  protected readonly countries = computed(() => this.signup.availability()?.countries ?? []);
  /** A form with no country to choose could not be sent, and nothing said why. */
  protected readonly countriesUnread = this.signup.availabilityUnread;
  /** Each country as every screen names it, in the order of those names. */
  protected readonly countryOptions = computed(() =>
    countriesNamed(this.countries(), this.language.current()).map(({ code, label }) => ({
      value: code,
      label,
      testId: `signup-country-${code}`,
    })),
  );
  /** A name past its limit is said with its count, kept whole, until it fits. */
  protected readonly lengthSaidOf = lengthSaidOf;
  protected readonly form = new FormGroup({
    displayName: new FormControl('', {
      nonNullable: true,
      validators: [onTypedText(Validators.required), Validators.maxLength(120)],
    }),
    password: new FormControl('', {
      nonNullable: true,
      validators: [Validators.required],
    }),
    companyName: new FormControl('', {
      nonNullable: true,
      validators: [onTypedText(Validators.required), Validators.maxLength(160)],
    }),
    countryCode: new FormControl('', { nonNullable: true, validators: [Validators.required] }),
    // The company's zone starts as the one this browser is in, which is right for nearly everyone who signs up.
    timezone: new FormControl(Intl.DateTimeFormat().resolvedOptions().timeZone, {
      nonNullable: true,
      validators: [onTypedText(Validators.required)],
    }),
  });
  /** The shortest password the API takes, said in the hint and the refusal once read. */
  protected readonly passwordMin = heldToPasswordRule(this.form.controls.password);

  async ngOnInit(): Promise<void> {
    this.signup.forget();
    await Promise.all([this.signup.loadAvailability(), this.signup.loadLink(this.token())]);
  }
  /** The countries alone, beside a link already read, so what is typed stays. */
  protected readCountriesAgain(): void {
    void this.signup.loadAvailability();
  }

  /** « Réessayer », offered only when the server could not be reached: the link read again. */
  protected readAgain(): void {
    void this.signup.loadLink(this.token());
  }

  protected async submit(): Promise<void> {
    if (this.busy() || revealInvalid(this.form, this.host)) return;
    const value = this.form.getRawValue();
    await this.step.run(
      () =>
        this.signup.complete(this.token(), {
          displayName: typedText(value.displayName),
          password: value.password,
          companyName: typedText(value.companyName),
          countryCode: value.countryCode,
          timezone: typedText(value.timezone),
        }),
      // A name already taken is said under the company's name, a breached password under the password: the words
      // say what to change there, and typing there takes them away.
      (refusals) =>
        refusals.filter((refusal) => {
          const control = this.form.get(refusal.field);
          if (control === null) return true;
          control.setErrors({ refused: this.step.wordsOf(refusal) });
          control.markAsTouched();
          return false;
        }),
    );
  }
}
