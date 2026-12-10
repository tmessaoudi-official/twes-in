// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  afterNextRender,
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  inject,
  Injector,
  signal,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { TranslatePipe } from '@ngx-translate/core';
import { ProofForm } from '../shared/step-up/proof-form';
import type { StepUpOutcome } from '../shared/step-up/step-up-proof';
import { AuthFacade } from './auth-facade';
import { type AgainEnd, SignInAgain } from './sign-in-again';

/** What the person chose, or how the sign-in over the page ended; nothing when the question was closed (stay). */
export type AgainAnswer = AgainEnd | 'stay' | 'leave';

/**
 * Asked by the shell when the session lapses over unsaved work, before anything is forgotten: sign in again here and
 * keep the page, stay on it to copy what was typed, or leave it. Signing in asks what the account's step-up asks, through
 * the one proof form, for the account the page was opened with.
 */
@Component({
  selector: 'app-sign-in-again-dialog',
  imports: [MatButtonModule, MatDialogModule, ProofForm, TranslatePipe],
  providers: [SignInAgain],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title data-testid="again-title">{{ 'session_again.title' | translate }}</h2>
    @if (proving()) {
      <app-proof-form
        testIds="again"
        confirmKey="session_again.confirm"
        [asked]="asked"
        [passkeySupported]="passkeySupported"
        [byPassword]="byPassword"
        [byPasskey]="byPasskey"
        (closed)="proved($event)"
      >
        <p>{{ 'session_again.intro' | translate }}</p>
        <p class="font-medium" data-testid="again-email">
          <bdi>{{ lapsed.email }}</bdi>
        </p>
      </app-proof-form>
    } @else {
      <mat-dialog-content>
        <p data-testid="again-unsaved">{{ 'session_again.unsaved' | translate }}</p>
      </mat-dialog-content>
      <mat-dialog-actions align="end">
        <button
          mat-button
          type="button"
          class="twes-danger"
          (click)="ref.close('leave')"
          data-testid="again-leave"
        >
          {{ 'session_again.leave' | translate }}
        </button>
        <button mat-button type="button" (click)="ref.close('stay')" data-testid="again-stay">
          {{ 'session_again.stay' | translate }}
        </button>
        <button mat-flat-button type="button" (click)="signIn()" data-testid="again-sign-in">
          {{ 'session_again.sign_in' | translate }}
        </button>
      </mat-dialog-actions>
    }
  `,
})
export class SignInAgainDialog {
  protected readonly ref = inject<MatDialogRef<SignInAgainDialog, AgainAnswer>>(MatDialogRef);
  private readonly again = inject(SignInAgain);
  private readonly auth = inject(AuthFacade);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly injector = inject(Injector);
  /** Read when the session lapsed: the page's account and company, which only a sign-in as the same resumes. */
  protected readonly lapsed = this.lapsedSession();
  protected readonly asked = this.auth.proofAsked();
  protected readonly passkeySupported = this.auth.passkeySupported();
  protected readonly proving = signal(false);
  /** How the sign-in ended, held while the proof form closes. */
  private end: AgainEnd = 'resumed';

  protected readonly byPassword = (password: string, code: string | null) =>
    this.settled(this.again.withPassword(password, code));
  protected readonly byPasskey = () => this.settled(this.again.withPasskey());

  constructor() {
    this.again.begin(this.lapsed);
  }

  protected signIn(): void {
    this.proving.set(true);
    // A press opened the form: the cursor goes to what is typed first.
    afterNextRender(
      () =>
        this.host.nativeElement
          .querySelector<HTMLInputElement>('[data-testid="again-password"]')
          ?.focus(),
      { injector: this.injector },
    );
  }

  /** The form closes confirmed once the sign-in ended one way or another; given up, it goes back to the question. */
  protected proved(done: boolean): void {
    if (done) this.ref.close(this.end);
    else this.proving.set(false);
  }

  private async settled(attempt: Promise<StepUpOutcome | AgainEnd>): Promise<StepUpOutcome> {
    const outcome = await attempt;
    if (outcome === 'resumed' || outcome === 'moved' || outcome === 'elsewhere') {
      this.end = outcome;
      return 'confirmed';
    }
    return outcome;
  }

  private lapsedSession() {
    const me = this.auth.me();
    if (me === null) throw new Error('The sign-in again is asked only of a signed-in page.');
    return { userId: me.user.id, email: me.user.email, companyId: me.company?.id ?? null };
  }
}
