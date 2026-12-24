// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import type { ReadFailure } from '../shared/errors/unknown-refusal';
import { FileSaver } from '../shared/files/save-file';
import type { FieldOption } from '../shared/form/form-types';
import { Select } from '../shared/form/select';
import { StepUp } from '../shared/step-up/step-up';
import { DayPipe } from '../shared/i18n/format-pipes';
import { ExpensesFacade } from './expenses-facade';
import type { TejFileAnswer } from './expenses-types';

export interface TejFileDialogData {
  companyId: string;
  /** The months that are over, the latest first, each named for the reader. */
  months: FieldOption[];
}

/**
 * A month's withholdings as the TEJ platform's file (docs/SPEC.md § 7, 2026-09-26 00:22): downloaded for the person
 * to file on the platform, or, when a payment holds the month back, each such payment named with what it lacks.
 * The screen says what the file is, and nothing about whether the platform will accept it.
 */
@Component({
  selector: 'app-tej-file-dialog',
  imports: [
    MatButtonModule,
    MatDialogModule,
    FormsModule,
    Select,
    RefusalPipe,
    RouterLink,
    TranslatePipe,
    DayPipe,
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title data-testid="tej-file-title">
      {{ 'expenses.tej_file.title' | translate }}
    </h2>
    <mat-dialog-content>
      <!-- Material's own display beats a layout class on mat-dialog-content: the layout goes on a div inside it. -->
      <div class="flex flex-col gap-4">
        <p class="text-sm text-on-surface-variant">{{ 'expenses.tej_file.intro' | translate }}</p>
        <!-- One question, so one field: the month, the last one over first. -->
        <div class="mt-2 flex w-full flex-col gap-1.5">
          <label id="tej-month-label" class="twes-field-label" for="tej-month-input">{{
            'expenses.tej_file.month' | translate
          }}</label>
          <app-select
            inputId="tej-month-input"
            labelledBy="tej-month-label"
            testId="tej-month"
            [options]="months"
            [ngModel]="month()"
            (ngModelChange)="choose($event)"
          />
        </div>
        @if (refusal(); as refused) {
          <div role="alert" class="flex flex-col gap-2" data-testid="tej-refusal">
            <p class="font-semibold text-error">
              {{ 'expenses.tej_file.refused.' + refused.code | translate: refused.params }}
            </p>
            @if (refused.expenses.length > 0) {
              <ul class="flex flex-col gap-2">
                @for (expense of refused.expenses; track expense.id) {
                  <li class="text-sm" [attr.data-testid]="'tej-refused-' + expense.id">
                    <a [routerLink]="['/expenses', expense.id]" (click)="ref.close(false)">
                      <bdi>{{ expense.description }}</bdi>
                    </a>
                    · {{ expense.paidOn | day }}
                    @if (expense.vendorName) {
                      · <bdi>{{ expense.vendorName }}</bdi>
                    }
                    <span class="block text-on-surface-variant">
                      @for (problem of expense.problems; track problem; let last = $last) {
                        {{ 'expenses.tej_file.problems.' + problem | translate
                        }}{{ last ? '' : ' · ' }}
                      }
                    </span>
                  </li>
                }
              </ul>
            }
          </div>
        }
        @if (failed(); as failure) {
          <!-- read-retry: « Télécharger » below makes the file again; it is the way to try again. -->
          <p role="alert" class="text-error" data-testid="tej-failed">
            {{ 'expenses.tej_file.failed' | translate }}
            @if (failure !== 'network') {
              {{ failure | refusal: 'feedback' }}
            }
          </p>
        }
      </div>
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="ref.close(false)" data-testid="tej-close">
        {{ 'expenses.tej_file.close' | translate }}
      </button>
      <button
        mat-flat-button
        type="button"
        (click)="download()"
        [disabled]="facade.busy()"
        data-testid="tej-download"
      >
        {{ 'expenses.tej_file.download' | translate }}
      </button>
    </mat-dialog-actions>
  `,
})
export class TejFileDialog {
  protected readonly ref = inject<MatDialogRef<TejFileDialog, boolean>>(MatDialogRef);
  protected readonly facade = inject(ExpensesFacade);
  private readonly data = inject<TejFileDialogData>(MAT_DIALOG_DATA);
  private readonly saver = inject(FileSaver);
  private readonly stepUp = inject(StepUp);

  protected readonly months = this.data.months;
  protected readonly month = signal(this.data.months[0]?.value ?? '');
  protected readonly refusal = signal<Extract<TejFileAnswer, { kind: 'refused' }> | null>(null);
  /** Why the file was not made: an answer is named after the sentence, a lost connection adds nothing to it. */
  protected readonly failed = signal<ReadFailure | null>(null);

  /** Another month: what was said of the one asked before no longer holds, and neither sentence names its month. */
  protected choose(month: string): void {
    this.month.set(month);
    this.refusal.set(null);
    this.failed.set(null);
  }

  protected async download(): Promise<void> {
    const month = this.month();
    if (month === '' || this.facade.busy()) return;
    this.refusal.set(null);
    let answer = await this.facade.tejFile(this.data.companyId, month);
    // The file carries every vendor withheld that month, so it waits, as every export does, for a recent proof.
    if (answer?.kind === 'step_up') {
      if (!(await this.stepUp.request('step_up.intro_export'))) return;
      answer = await this.facade.tejFile(this.data.companyId, month);
    }
    // A failure an interceptor has said already (the demo's refusal) leaves no error, and no line here either.
    // Nor does an answer about a month left meanwhile, which would be read as the one chosen since.
    const still = this.month() === month;
    const failure = this.facade.error();
    // Said here: the list behind, which shows the same facade's error, was refused nothing.
    this.facade.clearError();
    this.failed.set(
      still && answer === null && failure !== null
        ? typeof failure === 'string'
          ? 'network'
          : failure
        : null,
    );
    if (answer === null) return;
    if (answer.kind === 'refused') {
      if (still) this.refusal.set(answer);
      return;
    }
    if (answer.kind === 'step_up') {
      this.failed.set(still ? 'network' : null);
      return;
    }
    this.saver.save(answer.file, answer.filename);
    this.ref.close(true);
  }
}
