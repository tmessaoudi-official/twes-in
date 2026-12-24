// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, inject, signal, viewChild } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { type DialogSubject, DialogSubjectLine } from '../shared/documents/dialog-subject';
import type { FormAnswer } from '../shared/feedback/request-state';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { buildFormGroup } from '../shared/form/form-builder';
import { FormStep } from '../shared/form/form-step';
import type { PickOption } from '../shared/form/pick-field';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { paidVendorForm } from './expense-forms';
import type { ExpenseRow } from './expenses-types';

export interface ExpenseVendorDialogData {
  /** The expense put right. */
  readonly subject: DialogSubject;
  /** The vendor the expense names now, as the box reads it. */
  readonly current: PickOption;
  /** Whether the payment withheld something: its declaration, if already sent, is put right elsewhere. */
  readonly withheld: boolean;
  readonly search: (words: string) => Promise<readonly PickOption[]>;
  /** Names the vendor chosen; the dialog stays open on a refusal, said under the field. */
  readonly save: (vendorId: string) => Promise<FormAnswer<ExpenseRow>>;
}

/** « Corriger le fournisseur » of a paid expense: closes on the expense the API kept, or null for one left as it was. */
@Component({
  selector: 'app-expense-vendor-dialog',
  imports: [DialogSubjectLine, MatButtonModule, MatDialogModule, TranslatePipe, DescriptorForm],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title data-testid="expense-vendor-dialog-title">
      {{ 'expenses.vendor_correction.title' | translate }}
      <app-dialog-subject [of]="data.subject" />
    </h2>
    <mat-dialog-content>
      <div class="flex flex-col gap-4">
        <p class="text-sm text-on-surface-variant">
          {{ 'expenses.vendor_correction.intro' | translate }}
        </p>
        @if (data.withheld) {
          <p class="text-sm" data-testid="expense-vendor-declared">
            {{ 'expenses.vendor_correction.declared' | translate }}
          </p>
        }
        <app-descriptor-form
          [descriptor]="descriptor"
          [form]="group"
          [pickers]="{ vendorId: { search: search, value: chosen() } }"
          testId="expense-vendor-form"
          (submitted)="save()"
        />
        @if (step.unplaced(); as said) {
          <p role="alert" class="text-sm text-error" data-testid="expense-vendor-refused">
            {{ said.key | translate: said.params }}
          </p>
        }
      </div>
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button
        mat-button
        type="button"
        (click)="ref.close(null)"
        data-testid="expense-vendor-dialog-keep"
      >
        {{ 'expenses.vendor_correction.keep' | translate }}
      </button>
      <button
        mat-flat-button
        type="button"
        [disabled]="step.busy()"
        (click)="save()"
        data-testid="expense-vendor-dialog-save"
      >
        {{ 'expenses.vendor_correction.save' | translate }}
      </button>
    </mat-dialog-actions>
  `,
})
export class ExpenseVendorDialog {
  protected readonly ref =
    inject<MatDialogRef<ExpenseVendorDialog, ExpenseRow | null>>(MatDialogRef);
  protected readonly data = inject<ExpenseVendorDialogData>(MAT_DIALOG_DATA);
  protected readonly step = new FormStep(inject(TranslateService), inject(RefusalFigures));
  protected readonly descriptor = paidVendorForm();
  protected readonly group = buildFormGroup(this.descriptor, { vendorId: this.data.current.id });
  protected readonly chosen = signal<PickOption | null>(this.data.current);
  private readonly known = new Map([[this.data.current.id, this.data.current]]);
  private readonly form = viewChild(DescriptorForm);

  constructor() {
    this.group
      .get('vendorId')
      ?.valueChanges.subscribe((id) => this.chosen.set(this.known.get(String(id)) ?? null));
  }

  protected readonly search = async (words: string): Promise<readonly PickOption[]> => {
    const found = await this.data.search(words);
    for (const vendor of found) this.known.set(vendor.id, vendor);
    return found;
  };

  protected async save(): Promise<void> {
    if (this.step.busy()) return;
    if (this.group.invalid) {
      this.form()?.showErrors();
      return;
    }
    const vendorId = String(this.group.getRawValue()['vendorId'] ?? '');
    // The vendor it names already: nothing to put right, and nothing to say was.
    if (vendorId === this.data.current.id) {
      this.ref.close(null);
      return;
    }
    const answer = await this.step.run(
      () => this.data.save(vendorId),
      (refusals) => this.form()?.showRefused(refusals) ?? refusals,
    );
    if (answer !== 'refused') this.ref.close(answer === null ? null : answer.kept);
  }
}
