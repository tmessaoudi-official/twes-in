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
import { MatDialog, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { Router } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { firstValueFrom } from 'rxjs';
import { Feedback } from '../shared/feedback/feedback';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { TextsParts } from '../shared/i18n/texts-part';
import { LiveChanges } from '../shared/realtime/live-changes';
import { ProofForm } from '../shared/step-up/proof-form';
import type { ProofAsked, StepUpOutcome } from '../shared/step-up/step-up-proof';
import { AuthFacade } from './auth-facade';
import { type AgainEnd, SignInAgain } from './sign-in-again';

/** What the person chose, or how the sign-in over the page ended; nothing when the question was closed (stay). */
export type AgainAnswer = AgainEnd | 'stay' | 'leave';

/**
 * Asked by `SessionEnd` when the session lapses over unsaved work, before anything is forgotten: sign in again here and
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
  /**
   * What the account's step-up asks, and always the password: where the passkey alone proves who is there, it still
   * does not sign that account in by itself.
   */
  protected readonly asked: ProofAsked = { ...this.auth.proofAsked(), password: true };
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

/**
 * Asks over the page whose session lapsed with something unsaved on it, and does what the answer means for the page:
 * signed in again it is kept and read again, moved to another account or company it is left for the home page. Says
 * whether the page stays, or the person still has to sign in.
 */
export async function signInAgainOver(injector: Injector): Promise<'settled' | 'sign_in'> {
  await injector.get(TextsParts).open('session-again');
  const answer = await firstValueFrom(
    injector
      .get(MatDialog)
      .open<SignInAgainDialog, unknown, AgainAnswer>(SignInAgainDialog, { width: '28rem' })
      .afterClosed(),
  );
  switch (answer) {
    case 'resumed':
      injector.get(Feedback).success('session_again.resumed');
      // What changed while the session was gone is read again; an open editor keeps what is typed.
      injector.get(LiveChanges).readAgain();
      return 'settled';
    case 'moved':
      // Another account or company now holds the session: the page's work is not theirs to save.
      injector.get(UnsavedChanges).savedAndLeaving();
      injector.get(Feedback).notice('session_again.moved');
      void injector.get(Router).navigateByUrl('/');
      return 'settled';
    case 'leave':
      injector.get(UnsavedChanges).savedAndLeaving();
      return 'sign_in';
    case 'elsewhere':
      return 'sign_in';
    default:
      // Stayed: the page keeps what is typed, to copy; the next refused request asks again.
      return 'settled';
  }
}
