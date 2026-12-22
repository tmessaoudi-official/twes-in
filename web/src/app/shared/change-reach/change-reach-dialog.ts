// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MAT_DIALOG_DATA, MatDialogModule, MatDialogRef } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { TranslatePipe } from '@ngx-translate/core';
import { ACTION_KIND_ICONS } from '../actions/screen-action';
import type { ReachedKind } from './change-reach-api';

/** The change about to be saved: a tax's values, a tax switched off, the company's VAT regime, a customer's tax regime. */
export type ReachingChange = 'tax' | 'tax_retired' | 'vat_regime' | 'customer_regime';

export interface ChangeReachData {
  readonly change: ReachingChange;
  /** What carries a tax the change concerns; empty when none, or when the reach could not be read. */
  readonly uses: readonly ReachedKind[];
  /** For a regime, what carries none of a family it now allows. */
  readonly lacking: readonly ReachedKind[];
  /** The reach could not be read: said, and the save is still the person's to make. */
  readonly unread: boolean;
}

/**
 * The kinds a change does something of their own to, said apart from what follows for the others: a recurring expense
 * drafts each copy through the checks of one typed anew, so a tax switched off refuses it where a draft keeps the tax.
 */
const OF_THEIR_OWN: Readonly<Partial<Record<ReachingChange, readonly string[]>>> = {
  tax: ['recurring_expense.model'],
  tax_retired: ['recurring_expense.model'],
};

/**
 * The consequence dialog before a change that touches what is still to be issued: it counts the documents the
 * change reaches and says what follows for them, refused at issue until corrected, issued as they stand, or issued
 * with the tax's new values, and never chooses for the person. Keeping the form is the first answer, saving the second.
 * A regime change is corrected by changing it back, so the question says so, as every confirmation does.
 */
@Component({
  selector: 'app-change-reach-dialog',
  imports: [MatButtonModule, MatDialogModule, MatIconModule, TranslatePipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title data-testid="change-reach-title">
      {{ 'change_reach.' + data.change + '.title' | translate }}
    </h2>
    <mat-dialog-content>
      @if (data.unread) {
        <p data-testid="change-reach-unread">{{ 'change_reach.unread' | translate }}</p>
      }
      @if (data.uses.length > 0) {
        <p>{{ 'change_reach.' + data.change + '.uses' | translate }}</p>
        <ul class="mt-2 list-disc ps-6" data-testid="change-reach-uses">
          @for (reached of data.uses; track reached.kind) {
            <li [attr.data-kind]="reached.kind">
              {{ 'change_reach.kinds.' + reached.kind | translate: { count: reached.count } }}
            </li>
          }
        </ul>
        @if (own.length < data.uses.length) {
          <p class="mt-2">{{ 'change_reach.' + data.change + '.uses_then' | translate }}</p>
        }
        @for (reached of own; track reached.kind) {
          <p class="mt-2" [attr.data-testid]="'change-reach-own-' + reached.kind">
            {{ 'change_reach.' + data.change + '.own.' + reached.kind | translate }}
          </p>
        }
      }
      @if (data.lacking.length > 0) {
        <p class="mt-3">{{ 'change_reach.' + data.change + '.lacking' | translate }}</p>
        <ul class="mt-2 list-disc ps-6" data-testid="change-reach-lacking">
          @for (reached of data.lacking; track reached.kind) {
            <li [attr.data-kind]="reached.kind">
              {{ 'change_reach.kinds.' + reached.kind | translate: { count: reached.count } }}
            </li>
          }
        </ul>
        <p class="mt-2">{{ 'change_reach.' + data.change + '.lacking_then' | translate }}</p>
      }
      <p class="mt-3 flex items-start gap-2 text-sm" data-testid="change-reach-kind">
        <mat-icon aria-hidden="true" class="shrink-0">{{ icon }}</mat-icon>
        <span
          ><strong>{{ 'actions.kind.corrigeable' | translate }}</strong> ·
          {{ 'change_reach.' + data.change + '.corrected' | translate }}</span
        >
      </p>
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button type="button" (click)="ref.close(false)" data-testid="change-reach-keep">
        {{ 'change_reach.keep' | translate }}
      </button>
      <button
        mat-flat-button
        type="button"
        (click)="ref.close(true)"
        data-testid="change-reach-save"
      >
        {{ 'change_reach.save' | translate }}
      </button>
    </mat-dialog-actions>
  `,
})
export class ChangeReachDialog {
  protected readonly ref = inject<MatDialogRef<ChangeReachDialog, boolean>>(MatDialogRef);
  protected readonly data = inject<ChangeReachData>(MAT_DIALOG_DATA);
  /** What the change reaches of the kinds it says something of their own about. */
  protected readonly own = this.data.uses.filter((reached) =>
    OF_THEIR_OWN[this.data.change]?.includes(reached.kind),
  );
  protected readonly icon = ACTION_KIND_ICONS.corrigeable;
}
