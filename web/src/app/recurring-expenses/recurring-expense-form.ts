// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, inject, viewChild } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { TranslatePipe } from '@ngx-translate/core';
import { type DialogSubject, DialogSubjectLine } from '../shared/documents/dialog-subject';
import { DescriptorForm } from '../shared/form/descriptor-form';
import type { DescriptorFormGroup } from '../shared/form/form-builder';
import type { FormDescriptor, FormField, FormValues } from '../shared/form/form-types';
import { scheduleFields, scheduleOf, scheduleValues } from '../shared/schedule/schedule';
import { type ScheduleAnswer, ScheduleAsk } from '../shared/schedule/schedule-ask';
import type {
  RecurringExpenseDraft,
  RecurringExpenseRevision,
  RecurringExpenseRow,
} from './recurring-expenses-types';
import { RecurringExpenseRefused } from './recurring-expenses-api';
import { refusalKey } from '../shared/errors/unknown-refusal';
import type { FieldError } from '../shared/form/form-builder';
import { failureOf } from '../shared/errors/unknown-refusal-api';

const TEXTS = 'expenses.recurring';

/**
 * When to draft, from which day and up to which, and whether the amount changes each time: what making an expense
 * recurring asks. A revision asks the same but the first day, which has passed or is kept.
 */
export function recurringExpenseForm(
  locale: string,
  today: string,
  revising: RecurringExpenseRow | null = null,
): FormDescriptor {
  const startsOn = revising?.startsOn ?? today;
  const days: FormField[] = [
    ...(revising === null
      ? [
          {
            id: 'startsOn',
            label: `${TEXTS}.fields.starts_on`,
            kind: 'date' as const,
            required: true,
            hint: `${TEXTS}.fields.starts_on_hint`,
            defaultValue: today,
          },
        ]
      : []),
    {
      id: 'endsOn',
      label: `${TEXTS}.fields.ends_on`,
      kind: 'date',
      hint: `${TEXTS}.fields.ends_on_hint`,
    },
    {
      id: 'variableAmount',
      label: `${TEXTS}.fields.variable_amount`,
      kind: 'checkbox',
      hint: `${TEXTS}.fields.variable_amount_hint`,
      span: 2,
    },
  ];
  return {
    id: revising === null ? 'make-recurring-expense' : 'revise-recurring-expense',
    sections: [
      {
        id: 'schedule',
        title: `${TEXTS}.${revising === null ? 'make' : 'revise'}.title`,
        description: `${TEXTS}.make.intro`,
        fields: [...scheduleFields(locale, startsOn), ...days],
      },
    ],
  };
}

function dayOrNull(value: FormValues[string] | undefined): string | null {
  const day = String(value ?? '');
  return day === '' ? null : day;
}

/** What the form holds as the request that makes the expense recurring. */
export function recurringExpenseDraft(
  modelExpenseId: string,
  values: FormValues,
): RecurringExpenseDraft {
  return {
    modelExpenseId,
    schedule: scheduleOf(values),
    startsOn: String(values['startsOn'] ?? ''),
    endsOn: dayOrNull(values['endsOn']),
    variableAmount: values['variableAmount'] === true,
  };
}

/** What a revision's form starts from: the row as read, which a save over a later one is merged against. */
export function recurringExpenseValues(row: RecurringExpenseRow): FormValues {
  return {
    ...scheduleValues(row.schedule),
    endsOn: row.endsOn ?? '',
    variableAmount: row.variableAmount,
  };
}

/**
 * What the form holds as a revision, on the version the row was read at; pausing is not asked here and stays as the
 * row has it.
 */
export function recurringExpenseRevision(
  row: RecurringExpenseRow,
  values: FormValues,
): RecurringExpenseRevision {
  return {
    schedule: scheduleOf(values),
    endsOn: dayOrNull(values['endsOn']),
    variableAmount: values['variableAmount'] === true,
    paused: row.paused,
    version: row.version,
  };
}

/** What a refusal no field carries says: its code's words, an answer it has no words for by its code. */
export function recurringExpenseFailure(error: unknown): FieldError {
  return refusalKey(
    `${TEXTS}.errors`,
    error instanceof RecurringExpenseRefused ? error.code : failureOf(error),
  );
}

export interface RecurringExpenseDialogData {
  /** The expense copied at each occurrence. */
  subject: DialogSubject;
  descriptor: FormDescriptor;
  group: DescriptorFormGroup;
  /** The title and the confirming word: « Rendre récurrente » or « Enregistrer ». */
  title: string;
  confirm: string;
  /** Makes or revises it with what the form holds, which stays open until it is kept. */
  send: (values: FormValues) => Promise<ScheduleAnswer>;
}

/**
 * « Rendre récurrente », asked over the expense, and its revision from the list: each occurrence from the first day on
 * drafts a copy, for a person to check and record; nothing is recorded by itself. Making or revising it is the page's,
 * through `send`.
 */
@Component({
  selector: 'app-recurring-expense-dialog',
  imports: [DialogSubjectLine, MatButtonModule, MatDialogModule, TranslatePipe, DescriptorForm],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title data-testid="recurring-expense-dialog-title">
      {{ data.title | translate }}
      <app-dialog-subject [of]="data.subject" />
    </h2>
    <mat-dialog-content>
      <app-descriptor-form
        [descriptor]="data.descriptor"
        [form]="data.group"
        testId="recurring-expense-form"
        [conflicts]="ask.conflicts()"
        (resolved)="ask.resolve($event)"
        (submitted)="answer()"
      />
      @if (ask.unplaced(); as said) {
        <p role="alert" class="text-sm text-error" data-testid="recurring-expense-dialog-refused">
          {{ said.key | translate: said.params }}
        </p>
      }
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button
        mat-button
        type="button"
        (click)="ref.close(null)"
        data-testid="recurring-expense-dialog-keep"
      >
        {{ 'expenses.recurring.cancel' | translate }}
      </button>
      <button
        mat-flat-button
        type="button"
        [disabled]="ask.busy()"
        (click)="answer()"
        data-testid="recurring-expense-dialog-confirm"
      >
        {{ data.confirm | translate }}
      </button>
    </mat-dialog-actions>
  `,
})
export class RecurringExpenseDialog {
  protected readonly ref = inject<MatDialogRef<RecurringExpenseDialog, null>>(MatDialogRef);
  protected readonly data = inject<RecurringExpenseDialogData>(MAT_DIALOG_DATA);
  protected readonly ask = new ScheduleAsk(this.data.group);
  private readonly form = viewChild(DescriptorForm);

  protected async answer(): Promise<void> {
    const done = await this.ask.send(
      this.data.send,
      () => this.form()?.showErrors(),
      (refusals) => this.form()?.showRefused(refusals) ?? refusals,
    );
    if (done) this.ref.close(null);
  }
}
