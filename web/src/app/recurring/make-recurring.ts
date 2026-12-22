// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { TranslatePipe } from '@ngx-translate/core';
import { DescriptorForm } from '../shared/form/descriptor-form';
import type { DescriptorFormGroup } from '../shared/form/form-builder';
import type { FieldConflict } from '../shared/form/form-merge';
import type { FormDescriptor, FormField, FormValues } from '../shared/form/form-types';
import {
  scheduleFailure,
  scheduleFields,
  scheduleOf,
  scheduleValues,
} from '../shared/schedule/schedule';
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

/** The fields a refusal can name with words of the recurring invoices' own; the schedule's have theirs. */
const REFUSED_FIELDS = new Set(['modelInvoiceId', 'startsOn', 'endsOn']);

/**
 * What a refusal says: a value refused in the field's own words where it has some, the schedule's for its own, else the
 * general line; any other refusal in its code's words, an answer it has no words for by its code.
 */
export function recurringFailure(error: unknown): FieldError {
  const code = error instanceof RecurringRefused ? error.code : failureOf(error);
  if (code !== 'invalid') return refusalKey('recurring.errors', code);
  const field = error instanceof RecurringRefused ? error.field : null;
  return (
    scheduleFailure(field) ??
    refusalKey('recurring.errors', field !== null && REFUSED_FIELDS.has(field) ? field : 'invalid')
  );
}

export interface MakeRecurringData {
  descriptor: FormDescriptor;
  group: DescriptorFormGroup;
  /** The title and the confirming word: « Rendre récurrente » or « Enregistrer ». */
  title: string;
  confirm: string;
  /** Asked again over a version saved since: the fields both sides changed, what is typed kept until one is chosen. */
  conflicts?: readonly FieldConflict[];
}

/**
 * « Rendre récurrente », asked over the invoice, and its revision from the list: each occurrence from the first day on
 * drafts a copy of it, for a person to issue; nothing is issued by itself. The dialog answers with what the form holds;
 * making or revising it is the page's.
 */
@Component({
  selector: 'app-make-recurring-dialog',
  imports: [MatButtonModule, MatDialogModule, TranslatePipe, DescriptorForm],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title data-testid="make-recurring-title">
      {{ data.title | translate }}
    </h2>
    <mat-dialog-content>
      <app-descriptor-form
        [descriptor]="data.descriptor"
        [form]="data.group"
        testId="make-recurring-form"
        [conflicts]="conflicts()"
        (resolved)="resolve($event)"
        (submitted)="make()"
      />
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="ref.close(null)" data-testid="make-recurring-keep">
        {{ 'recurring.cancel' | translate }}
      </button>
      <button mat-flat-button type="button" (click)="make()" data-testid="make-recurring-confirm">
        {{ data.confirm | translate }}
      </button>
    </mat-dialog-actions>
  `,
})
// refusals-placed: the dialog closes before its request is sent, so a refusal comes back as a toast naming the field
export class MakeRecurringDialog {
  protected readonly ref =
    inject<MatDialogRef<MakeRecurringDialog, FormValues | null>>(MatDialogRef);
  protected readonly data = inject<MakeRecurringData>(MAT_DIALOG_DATA);
  protected readonly conflicts = signal<readonly FieldConflict[]>(this.data.conflicts ?? []);

  /** Theirs replaces what is typed; mine keeps it. Either way the field is no longer in question. */
  protected resolve({ field, choice }: { field: string; choice: 'theirs' | 'mine' }): void {
    const conflict = this.conflicts().find((one) => one.field === field);
    if (conflict === undefined) return;
    if (choice === 'theirs') this.data.group.controls[field]?.setValue(conflict.theirs);
    this.conflicts.update((all) => all.filter((one) => one !== conflict));
  }

  protected make(): void {
    if (this.data.group.invalid) {
      this.data.group.markAllAsTouched();
      return;
    }
    this.ref.close(this.data.group.getRawValue() as FormValues);
  }
}
