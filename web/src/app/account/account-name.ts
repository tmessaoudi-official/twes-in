// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { saidAlready } from '../shared/errors/said-already';
import { refusalKey, type UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';
import { Feedback } from '../shared/feedback/feedback';
import type { FieldError } from '../shared/form/form-builder';
import { lengthSaid } from '../shared/form/length-said';
import { RefusedField } from '../shared/form/refused-field';
import { typedText } from '../shared/form/typed-text';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { AccountNameApi, AccountNameRefused, type AccountNameError } from './account-name-api';

/** The longest name the API keeps (`RenameAccount::MAX_LENGTH`). */
export const ACCOUNT_NAME_MAX = 120;

/**
 * « Votre nom »: how the account is named to the people of its companies, beside what it does. Anyone corrects their
 * own; nobody else's screen writes it.
 */
@Component({
  selector: 'app-account-name',
  imports: [MatButtonModule, MatFormFieldModule, MatInputModule, RefusedField, TranslatePipe],
  templateUrl: './account-name.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AccountName {
  private readonly api = inject(AccountNameApi);
  private readonly auth = inject(AuthFacade);
  private readonly feedback = inject(Feedback);

  private readonly saved = computed(() => this.auth.me()?.user.displayName ?? '');
  /** What is typed over the saved name; null while nothing is. */
  private readonly typed = signal<string | null>(null);
  protected readonly name = computed(() => this.typed() ?? this.saved());
  protected readonly changed = computed(() => typedText(this.name()) !== this.saved());
  protected readonly busy = signal(false);
  private readonly refused = signal<AccountNameError | UnknownRefusal | null>(null);

  /** What is wrong with the name now typed: the API's last answer, else this field's own two rules. */
  protected readonly said = computed<FieldError | null>(() => {
    const code = this.refused();
    if (code === 'value_required' || (this.typed() !== null && typedText(this.name()) === '')) {
      return { key: 'account.name.problems.value_required' };
    }
    const long = lengthSaid(typedText(this.name()), ACCOUNT_NAME_MAX);
    if (long !== null) return long;
    return code === null ? null : refusalKey('account.name.problems', code);
  });

  /** Whether the name now written would be refused again as it is; a server that did not answer is asked again. */
  protected readonly wrong = computed(() => {
    const name = typedText(this.name());
    const refused = this.refused();
    return (
      name === '' ||
      refused === 'value_required' ||
      refused === 'too_long' ||
      lengthSaid(name, ACCOUNT_NAME_MAX) !== null
    );
  });

  constructor() {
    inject(UnsavedChanges).declare(computed(() => (this.changed() ? 1 : 0)));
  }

  protected type(value: string): void {
    this.typed.set(value);
    this.refused.set(null);
  }

  /** Back to the saved name, nothing left to save. */
  forget(): void {
    this.typed.set(null);
    this.refused.set(null);
  }

  protected async save(): Promise<void> {
    if (this.busy() || !this.changed() || this.wrong()) return;
    const name = typedText(this.name());
    this.busy.set(true);
    this.refused.set(null);
    try {
      await this.api.save(name);
      this.auth.accountCorrected({ displayName: name });
      // Typed again while it was on its way, it is not the one just saved.
      if (typedText(this.name()) === name) this.forget();
      this.feedback.success('account.name.saved');
    } catch (error) {
      if (saidAlready(error)) return;
      this.refused.set(error instanceof AccountNameRefused ? error.code : failureOf(error));
    } finally {
      this.busy.set(false);
    }
  }
}
