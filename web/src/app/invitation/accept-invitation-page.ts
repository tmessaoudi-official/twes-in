// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  inject,
  input,
  OnInit,
} from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { Router, RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { RoleKeyPipe } from '../shared/i18n/role-key';
import { LegalLink } from '../shared/legal/legal-link';
import { InvitationFacade } from './invitation-facade';
import type { InvitationOffer } from './invitation-types';
import { Feedback } from '../shared/feedback/feedback';
import { SignedOutLayout } from '../auth/signed-out-layout';
import { revealInvalid } from '../shared/form/reveal-invalid';
import { PasswordToggle } from '../shared/form/password-toggle';
import { heldToPasswordRule } from '../shared/password/password-rule';
import { SpentBudget } from '../shared/errors/spent-budget';
import { ReadFailed } from '../shared/feedback/read-failed';
import { TypedFirst } from '../shared/a11y/typed-first';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { lengthSaidOf } from '../shared/form/length-said';
import { onTypedText, typedText } from '../shared/form/typed-text';

/**
 * The page an invitation link opens. It is reached logged out: the link comes from a mail client and, under
 * SameSite=Strict, arrives with no session cookie at all.
 */
@Component({
  selector: 'app-accept-invitation-page',
  imports: [
    RefusalPipe,
    TypedFirst,
    ReadFailed,
    PasswordToggle,
    SignedOutLayout,
    ReactiveFormsModule,
    MatFormFieldModule,
    MatInputModule,
    MatButtonModule,
    TranslatePipe,
    RoleKeyPipe,
    LegalLink,
    RouterLink,
  ],
  templateUrl: './accept-invitation-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AcceptInvitationPage implements OnInit {
  /** Bound from the route parameter by withComponentInputBinding(). */
  readonly token = input('');

  /** When a spent budget may be tried again, for a refusal's `retry`. */
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  protected readonly budget = inject(SpentBudget);
  private readonly invitation = inject(InvitationFacade);
  private readonly router = inject(Router);
  private readonly feedback = inject(Feedback);

  protected readonly offer = this.invitation.offer;
  protected readonly busy = this.invitation.busy;
  protected readonly error = this.invitation.error;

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
  });
  /** The shortest password the API takes, said in the hint and the refusal once read. */
  protected readonly passwordMin = heldToPasswordRule(this.form.controls.password);

  async ngOnInit(): Promise<void> {
    this.invitation.forget();
    await this.invitation.load(this.token());
  }

  /** « Réessayer », offered only when the server could not be reached: the link read again. */
  protected readAgain(): void {
    void this.invitation.load(this.token());
  }

  protected async submit(): Promise<void> {
    if (this.busy() || revealInvalid(this.form, this.host)) return;
    const { displayName, password } = this.form.getRawValue();
    const offer = this.offer();
    if (await this.invitation.accept(this.token(), typedText(displayName), password)) {
      await this.joined(offer);
    }
  }

  /** The address already has an account: nothing to fill in, and signing in stays a separate step. */
  protected async join(): Promise<void> {
    if (this.busy()) {
      return;
    }
    const offer = this.offer();
    if (await this.invitation.accept(this.token())) await this.joined(offer);
  }

  /**
   * The account is a member now, but no session was opened: signing in is a separate, deliberate step. The address is
   * named with the company, since a browser signed in as someone else goes on to that person's own home.
   */
  private async joined(offer: InvitationOffer | null): Promise<void> {
    if (offer !== null) {
      this.feedback.success('invitation.joined', {
        email: offer.email,
        company: offer.companyName,
      });
    }
    await this.router.navigateByUrl('/login');
  }
}
