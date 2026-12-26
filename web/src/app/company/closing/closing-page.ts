// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  ElementRef,
  inject,
  OnInit,
  signal,
} from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { unsavedChanges } from '../../shared/form/dirty-count';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { AuthFacade } from '../../auth/auth-facade';
import { runAction } from '../../shared/actions/run-action';
import { Feedback } from '../../shared/feedback/feedback';
import { DayCalendarButton } from '../../shared/form/day-calendar-button';
import { DayInput } from '../../shared/form/day-input';
import { FormStep } from '../../shared/form/form-step';
import { RefusalFigures } from '../../shared/form/refusal-figures';
import { firstWrongShown, revealInvalid } from '../../shared/form/reveal-invalid';
import { todayIn } from '../../shared/i18n/format';
import { DayPipe } from '../../shared/i18n/format-pipes';
import { FormatFacade } from '../../shared/i18n/format-facade';
import { LiveChanges } from '../../shared/realtime/live-changes';
import { ConfirmDialog } from '../../shared/ui/confirm-dialog';
import type { ActionConfirm } from '../../shared/actions/screen-action';
import { ClosingApi, type ClosingError, ClosingRefused, type CompanyClosing } from './closing-api';
import { LatestRequest, requestState } from '../../shared/feedback/request-state';
import { ReadFailed } from '../../shared/feedback/read-failed';
import type { UnknownRefusal } from '../../shared/errors/unknown-refusal';
import { RefusalPipe } from '../../shared/errors/refusal-pipe';
import { failureOf } from '../../shared/errors/unknown-refusal-api';

/**
 * « Clôture des comptes »: the last day of the closed period, and closing through a later one. Once closed, no
 * document is dated on or before that day, and a closed period never opens again, so the question before closing says
 * it is final. Today is never closed: the day still being worked stays open.
 */
@Component({
  selector: 'app-closing-page',
  imports: [
    RefusalPipe,
    ReadFailed,
    DayCalendarButton,
    DayInput,
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatInputModule,
    TranslatePipe,
    DayPipe,
  ],
  templateUrl: './closing-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ClosingPage implements OnInit {
  private readonly api = inject(ClosingApi);
  private readonly auth = inject(AuthFacade);
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private readonly showFirstWrong = firstWrongShown();
  private readonly dialog = inject(MatDialog);
  private readonly feedback = inject(Feedback);
  private readonly format = inject(FormatFacade);
  /** The words of a rule the day broke, its own day in the reader's format, said under the day. */
  private readonly words = new FormStep(inject(TranslateService), inject(RefusalFigures));

  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  protected readonly closing = signal<CompanyClosing | null>(null);
  /** What was refused; a reload after another person's change leaves a refused closing on the screen. */
  private readonly reads = new LatestRequest();
  private readonly requests = requestState<ClosingError | UnknownRefusal>((error) =>
    error instanceof ClosingRefused ? error.code : failureOf(error),
  );
  protected readonly error = this.requests.error;
  protected readonly readFailed = this.requests.readFailed;
  protected readonly busy = signal(false);
  /** The last day that may be closed: yesterday, on the company's own calendar. */
  protected readonly latest = computed(() => dayBefore(todayIn(this.company()?.timezone)));
  protected readonly form = new FormGroup({
    day: new FormControl('', { nonNullable: true, validators: Validators.required }),
  });
  /** A day typed and not closed through: leaving or reloading would lose it, so the page is held while it is there. */
  protected readonly changes = unsavedChanges(signal(this.form), signal(null));

  /** « Réessayer », offered only after a read failed: read again as on opening. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId) void this.load(companyId);
  }

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (companyId) {
      this.live.reloadOn(['company'], () => this.load(companyId), this.destroyRef);
      await this.load(companyId);
    }
  }

  protected close(): void {
    const companyId = this.company()?.id;
    const day = this.form.controls.day.value;
    // A day missing or not one is said under the field, the cursor there; a typed « 31/02 » went on to the API.
    if (!companyId || this.busy() || revealInvalid(this.form, this.host)) return;
    runAction(
      {
        run: () => void this.closeThrough(companyId, day),
        confirm: {
          kind: 'definitif',
          title: 'company.closing.ask.title',
          message: 'company.closing.ask.message',
          messageParams: { day: this.format.day(day) },
          confirmLabel: 'company.closing.ask.confirm',
          keepLabel: 'company.closing.ask.keep',
        },
      },
      (confirm) =>
        this.dialog
          .open<ConfirmDialog, ActionConfirm, boolean>(ConfirmDialog, {
            data: confirm,
            autoFocus: 'dialog',
          })
          .afterClosed(),
    );
  }

  private async closeThrough(companyId: string, day: string): Promise<void> {
    this.busy.set(true);
    this.requests.clearError();
    try {
      const closing = await this.api.closeThrough(companyId, day);
      // A reading asked before this closing would put back the day before it.
      this.reads.next();
      // answer-order: the closing's own answer, newer than every read, which the line above drops.
      this.closing.set(closing);
      if (this.form.controls.day.value === day) this.form.reset();
      this.feedback.effect('company.closing.closed', {}, 'definitif');
    } catch (error) {
      // A day not before today or before the one closed is said under the day, with the day it may be at the latest
      // or at the earliest; typing another takes the words away.
      const refusal =
        error instanceof ClosingRefused
          ? error.refusals.find((each) => each.field === 'closedThrough')
          : undefined;
      if (refusal === undefined) {
        this.requests.refuse(error);
      } else {
        const control = this.form.controls.day;
        control.setErrors({ refused: this.words.wordsOf(refusal) });
        control.markAsTouched();
        this.showFirstWrong();
      }
    } finally {
      this.busy.set(false);
    }
  }

  private async load(companyId: string): Promise<void> {
    await this.requests.read(() =>
      this.reads.take(
        () => this.api.read(companyId),
        (closing) => this.closing.set(closing),
      ),
    );
  }
}

/** The day before an ISO day, by the calendar alone. */
function dayBefore(day: string): string {
  const date = new Date(`${day}T00:00:00Z`);
  date.setUTCDate(date.getUTCDate() - 1);
  return date.toISOString().slice(0, 10);
}
