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
  RecurringInvoiceDraft,
  RecurringInvoiceRevision,
  RecurringInvoiceRow,
} from './recurring-types';
import { RecurringRefused } from './recurring-api';
import { refusalKey } from '../shared/errors/unknown-refusal';
import type { FieldError } from '../shared/form/form-builder';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/**
 * When, from which day and up to which: what making an invoice recurring asks. When is the shared schedule (docs/SPEC.md
 * § 7, 2026-10-15 17:46): any interval, a month or a year on a date, its last day or one of its weekdays. A revision
 * asks the same but the first day, which has passed or is kept.
 */
export function makeRecurringForm(
  locale: string,
  today: string,
  revising: RecurringInvoiceRow | null = null,
): FormDescriptor {
  const first: FormField[] =
    revising === null
      ? [
          {
            id: 'startsOn',
            label: 'recurring.fields.starts_on',
            kind: 'date',
            required: true,
            hint: 'recurring.fields.starts_on_hint',
            defaultValue: today,
          },
        ]
      : [];
  return {
    id: revising === null ? 'make-recurring' : 'revise-recurring',
    sections: [
      {
        id: 'schedule',
        title: `recurring.${revising === null ? 'make' : 'revise'}.title`,
        description: 'recurring.make.intro',
        fields: [
          ...scheduleFields(locale, revising?.startsOn ?? today),
          ...first,
          {
            id: 'endsOn',
            label: 'recurring.fields.ends_on',
            kind: 'date',
            hint: 'recurring.fields.ends_on_hint',
          },
        ],
      },
    ],
  };
}

function dayOrNull(value: FormValues[string] | undefined): string | null {
  const day = String(value ?? '');
  return day === '' ? null : day;
}

/** What the form holds as the request that makes the invoice recurring. */
export function recurringDraft(modelInvoiceId: string, values: FormValues): RecurringInvoiceDraft {
  return {
    modelInvoiceId,
    schedule: scheduleOf(values),
    startsOn: String(values['startsOn'] ?? ''),
    endsOn: dayOrNull(values['endsOn']),
  };
}

/** What a revision's form starts from: the row as read, which a save over a later one is merged against. */
export function recurringValues(row: RecurringInvoiceRow): FormValues {
  return { ...scheduleValues(row.schedule), endsOn: row.endsOn ?? '' };
}

/**
 * What the form holds as a revision, on the version the row was read at; pausing is not asked here and stays as the
 * row has it.
 */
export function recurringRevision(
  row: RecurringInvoiceRow,
  values: FormValues,
): RecurringInvoiceRevision {
  return {
    schedule: scheduleOf(values),
    endsOn: dayOrNull(values['endsOn']),
    paused: row.paused,
    version: row.version,
  };
}

/** What a refusal no field carries says: its code's words, an answer it has no words for by its code. */
export function recurringFailure(error: unknown): FieldError {
  return refusalKey(
    'recurring.errors',
    error instanceof RecurringRefused ? error.code : failureOf(error),
  );
}

export interface MakeRecurringData {
  /** The invoice copied at each occurrence. */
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
 * « Rendre récurrente », asked over the invoice, and its revision from the list: each occurrence from the first day on
 * drafts a copy of it, for a person to issue; nothing is issued by itself. Making or revising it is
 * the page's, through `send`.
 */
@Component({
  selector: 'app-make-recurring-dialog',
  imports: [DialogSubjectLine, MatButtonModule, MatDialogModule, TranslatePipe, DescriptorForm],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title data-testid="make-recurring-title">
      {{ data.title | translate }}
      <app-dialog-subject [of]="data.subject" />
    </h2>
    <mat-dialog-content>
      <app-descriptor-form
        [descriptor]="data.descriptor"
        [form]="data.group"
        testId="make-recurring-form"
        [conflicts]="ask.conflicts()"
        (resolved)="ask.resolve($event)"
        (submitted)="make()"
      />
      @if (ask.unplaced(); as said) {
        <p role="alert" class="text-sm text-error" data-testid="make-recurring-refused">
          {{ said.key | translate: said.params }}
        </p>
      }
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="ref.close(null)" data-testid="make-recurring-keep">
        {{ 'recurring.cancel' | translate }}
      </button>
      <button
        mat-flat-button
        type="button"
        [disabled]="ask.busy()"
        (click)="make()"
        data-testid="make-recurring-confirm"
      >
        {{ data.confirm | translate }}
      </button>
    </mat-dialog-actions>
  `,
})
export class MakeRecurringDialog {
  protected readonly ref = inject<MatDialogRef<MakeRecurringDialog, null>>(MatDialogRef);
  protected readonly data = inject<MakeRecurringData>(MAT_DIALOG_DATA);
  protected readonly ask = new ScheduleAsk(this.data.group);
  private readonly form = viewChild(DescriptorForm);

  protected async make(): Promise<void> {
    const done = await this.ask.send(
      this.data.send,
      () => this.form()?.showErrors(),
      (refusals) => this.form()?.showRefused(refusals) ?? refusals,
    );
    if (done) this.ref.close(null);
  }
}
