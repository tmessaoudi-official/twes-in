// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, inject, viewChild } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import type { FormAnswer } from '../../shared/feedback/request-state';
import { DescriptorForm } from '../../shared/form/descriptor-form';
import { buildFormGroup } from '../../shared/form/form-builder';
import { FormStep } from '../../shared/form/form-step';
import { RefusalFigures } from '../../shared/form/refusal-figures';
import { lotDateForm, lotDateInput, type StockListRow } from '../inventory-forms';
import type { StockLotRow } from '../inventory-types';

export interface LotDateDialogData {
  /** The lot, as the stock list shows it: what its goods are, its code and the date it carries. */
  row: StockListRow;
  /** Writes the date, none for goods that carry none; the dialog stays open on a refusal and says it under its field. */
  correct: (expiresOn: string | null) => Promise<FormAnswer<StockLotRow>>;
}

/** The date a lot is used by, put right where it was typed wrong; it answers the lot as kept, for the page to say it. */
@Component({
  selector: 'app-lot-date-dialog',
  imports: [MatButtonModule, MatDialogModule, TranslatePipe, DescriptorForm],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title data-testid="lot-date-title">{{ 'lot_date.title' | translate }}</h2>
    <mat-dialog-content>
      <p class="font-semibold" data-testid="lot-date-product">
        <bdi>{{ data.row.productReference }}</bdi> — <bdi>{{ data.row.productName }}</bdi>
      </p>
      <dl class="mb-4 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
        <dt>{{ 'inventory.stock.fields.lot' | translate }}</dt>
        <dd data-testid="lot-date-lot">
          <bdi>{{ data.row.lotCode }}</bdi>
        </dd>
      </dl>
      <p class="mb-4" data-testid="lot-date-intro">{{ 'lot_date.intro' | translate }}</p>
      <app-descriptor-form
        [descriptor]="descriptor"
        [form]="group"
        testId="lot-date-form"
        (submitted)="save()"
      />
      @if (step.unplaced(); as said) {
        <p role="alert" class="text-sm text-error" data-testid="lot-date-refused">
          {{ said.key | translate: said.params }}
        </p>
      }
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="ref.close(null)" data-testid="lot-date-keep">
        {{ 'lot_date.keep' | translate }}
      </button>
      <button
        mat-flat-button
        type="button"
        [disabled]="step.busy()"
        (click)="save()"
        data-testid="lot-date-save"
      >
        {{ 'lot_date.save' | translate }}
      </button>
    </mat-dialog-actions>
  `,
})
export class LotDateDialog {
  protected readonly ref = inject<MatDialogRef<LotDateDialog, StockLotRow | null>>(MatDialogRef);
  protected readonly data = inject<LotDateDialogData>(MAT_DIALOG_DATA);
  protected readonly descriptor = lotDateForm();
  protected readonly group = buildFormGroup(this.descriptor, {
    expiresOn: this.data.row.lotExpiresOn ?? '',
  });
  protected readonly step = new FormStep(inject(TranslateService), inject(RefusalFigures));
  private readonly form = viewChild(DescriptorForm);

  /** Writes through the page, which owns the company; closes once kept, or on a failure the page says. */
  protected async save(): Promise<void> {
    if (this.group.invalid) {
      this.form()?.showErrors();
      return;
    }
    if (this.step.busy()) return;
    const answer = await this.step.run(
      () => this.data.correct(lotDateInput(this.group.getRawValue())),
      (refusals) => this.form()?.showRefused(refusals) ?? refusals,
    );
    if (answer === 'refused') return;
    this.ref.close(answer !== null && 'kept' in answer ? answer.kept : null);
  }
}
