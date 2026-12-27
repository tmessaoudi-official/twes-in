// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, inject, viewChild } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import type { FormAnswer } from '../../shared/feedback/request-state';
import { ReadFailed } from '../../shared/feedback/read-failed';
import { DescriptorForm } from '../../shared/form/descriptor-form';
import { FormStep } from '../../shared/form/form-step';
import { RefusalFigures } from '../../shared/form/refusal-figures';
import { AmountPipe, DayPipe, MomentPipe } from '../../shared/i18n/format-pipes';
import type { DescriptorFormGroup } from '../../shared/form/form-builder';
import type { FormDescriptor, FormValues } from '../../shared/form/form-types';
import type { StockMovementListRow } from '../inventory-forms';
import type { ReadFailure } from '../../shared/errors/unknown-refusal';
import type { ReceiptCostHistory } from '../inventory-types';

export interface ReceiptCostDialogData {
  descriptor: FormDescriptor;
  group: DescriptorFormGroup;
  /** The receipt, as the movements list names it, so the question says which it is for. */
  receipt: StockMovementListRow;
  /** Why what the company leaves to the receipt could not be read, a choice then missing from the form; null once it was. */
  choiceUnread: ReadFailure | null;
  /** The cost it has and those it replaced, when that cost is put right; null for a receipt still waiting for its first. */
  history: ReceiptCostHistory | null;
  /** Enters the cost; the dialog stays open on a refusal and says it under its field. */
  enter: (values: FormValues) => Promise<FormAnswer<unknown>>;
}

/**
 * The cost of a receipt asked of a cost reader: the one left « à compléter » by someone who could not read costs, or one
 * typed wrong and put right, whose cost and those it replaced are then shown with who typed them. It enters it through the
 * movements page and closes once it is kept.
 */
@Component({
  selector: 'app-receipt-cost-dialog',
  imports: [
    MatButtonModule,
    MatDialogModule,
    TranslatePipe,
    DescriptorForm,
    ReadFailed,
    AmountPipe,
    DayPipe,
    MomentPipe,
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title data-testid="receipt-cost-title">
      {{ (history ? 'receipt_cost_fix.title' : 'inventory.receipt_cost.title') | translate }}
    </h2>
    <mat-dialog-content>
      <p class="font-semibold" data-testid="receipt-cost-product">
        <bdi>{{ receipt.productLabel }}</bdi>
      </p>
      <dl class="mb-4 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
        <dt>{{ 'inventory.stock.fields.quantity' | translate }}</dt>
        <dd data-testid="receipt-cost-quantity">
          {{ receipt.quantity | amount: receipt.unitDecimals }}
        </dd>
        <dt>{{ 'inventory.stock.fields.at' | translate }}</dt>
        <dd data-testid="receipt-cost-at">{{ receipt.at | moment }}</dd>
        <dt>{{ 'inventory.stock.fields.location' | translate }}</dt>
        <dd data-testid="receipt-cost-location">
          <bdi>{{ receipt.locationLabel }}</bdi>
        </dd>
        @if (receipt.vendorName; as vendor) {
          <dt>{{ 'inventory.stock.fields.vendor' | translate }}</dt>
          <dd data-testid="receipt-cost-vendor">
            <bdi>{{ vendor }}</bdi>
            @if (receipt.supplierReference; as reference) {
              — <bdi>{{ reference }}</bdi>
            }
          </dd>
        }
        @if (receipt.receivedOn; as day) {
          <dt>{{ 'inventory.stock.fields.receivedOn' | translate }}</dt>
          <dd data-testid="receipt-cost-received">{{ day | day }}</dd>
        }
        @if (history; as had) {
          <dt>{{ 'receipt_cost_fix.now' | translate }}</dt>
          <dd data-testid="receipt-cost-current">
            @if (had.unitCost; as cost) {
              <bdi>{{ cost | amount: 4 }}</bdi>
            } @else {
              {{ 'receipt_cost_fix.none' | translate }}
            }
            @if (!had.typed) {
              — {{ 'receipt_cost_fix.nobody' | translate }}
            } @else if (had.typedBy; as name) {
              — {{ 'receipt_cost_fix.typed_by' | translate }} <bdi>{{ name }}</bdi>
            }
          </dd>
        }
      </dl>
      @if (history?.corrections?.length) {
        <h3 class="m-0 text-sm font-semibold">{{ 'receipt_cost_fix.replaced' | translate }}</h3>
        <ul class="mb-4 mt-1 list-none p-0 text-sm" data-testid="receipt-cost-replaced">
          @for (each of history?.corrections; track $index) {
            <li class="py-1">
              @if (each.unitCost; as cost) {
                <bdi class="font-medium">{{ cost | amount: 4 }}</bdi>
              } @else {
                {{ 'receipt_cost_fix.none' | translate }}
              }
              @if (each.typedBy; as name) {
                — {{ 'receipt_cost_fix.typed_by' | translate }} <bdi>{{ name }}</bdi>
              }
              <span class="block text-on-surface-variant">
                {{ 'receipt_cost_fix.until' | translate }} {{ each.at | moment }}
                @if (each.replacedBy; as name) {
                  — {{ 'receipt_cost_fix.replaced_by' | translate }} <bdi>{{ name }}</bdi>
                }
              </span>
            </li>
          }
        </ul>
      }
      <p class="mb-4" data-testid="receipt-cost-intro">
        {{ (history ? 'receipt_cost_fix.intro' : 'inventory.receipt_cost.intro') | translate }}
      </p>
      <app-descriptor-form
        [descriptor]="data.descriptor"
        [form]="data.group"
        testId="receipt-cost-form"
        (submitted)="enter()"
      />
      @if (data.choiceUnread) {
        <app-read-failed
          class="text-sm"
          testId="receipt-cost-unread"
          [failure]="data.choiceUnread"
          retryTestId="receipt-cost-retry"
          (retry)="ref.close('again')"
        >
          {{ 'cost_choice.unread' | translate }}
        </app-read-failed>
      }
      @if (step.unplaced(); as said) {
        <p role="alert" class="text-sm text-error" data-testid="receipt-cost-refused">
          {{ said.key | translate: said.params }}
        </p>
      }
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="ref.close(false)" data-testid="receipt-cost-keep">
        {{ (history ? 'receipt_cost_fix.keep' : 'inventory.receipt_cost.keep') | translate }}
      </button>
      <button
        mat-flat-button
        type="button"
        [disabled]="step.busy()"
        (click)="enter()"
        data-testid="receipt-cost-enter"
      >
        {{ (history ? 'receipt_cost_fix.fix' : 'inventory.receipt_cost.enter') | translate }}
      </button>
    </mat-dialog-actions>
  `,
})
export class ReceiptCostDialog {
  protected readonly ref = inject<MatDialogRef<ReceiptCostDialog, boolean | 'again'>>(MatDialogRef);
  protected readonly data = inject<ReceiptCostDialogData>(MAT_DIALOG_DATA);
  protected readonly receipt = this.data.receipt;
  protected readonly history = this.data.history;
  protected readonly step = new FormStep(inject(TranslateService), inject(RefusalFigures));
  private readonly form = viewChild(DescriptorForm);

  /** Enters through the page, which owns the company; closes once kept, or on a failure the page says. */
  protected async enter(): Promise<void> {
    const group = this.data.group;
    if (group.invalid) {
      this.form()?.showErrors();
      return;
    }
    if (this.step.busy()) return;
    const answer = await this.step.run(
      () => this.data.enter(group.getRawValue()),
      (refusals) => this.form()?.showRefused(refusals) ?? refusals,
    );
    if (answer !== 'refused') this.ref.close(answer !== null);
  }
}
