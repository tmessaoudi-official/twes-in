// SPDX-License-Identifier: AGPL-3.0-or-later

import { NgTemplateOutlet } from '@angular/common';
import { ChangeDetectionStrategy, Component, input, viewChild } from '@angular/core';
import { TranslatePipe } from '@ngx-translate/core';
import { AmountPipe, QuantityPipe } from '../shared/i18n/format-pipes';
import { rowsWhenNarrow, ScrollBox } from '../shared/ui/scroll-box';
import type { PurchaseOrderLine } from './purchases-types';

/**
 * The lines of an order that can no longer change, read as `IssuedLines` reads a sale's: a table where all of it shows,
 * and on a phone or a narrow page one entry per line, what was ordered and its net first, then its quantity, its price,
 * what came and what is still expected. The price and the net are costs, drawn for whoever may read them.
 */
@Component({
  selector: 'app-purchase-order-lines-read',
  imports: [NgTemplateOutlet, TranslatePipe, AmountPipe, QuantityPipe, ScrollBox],
  templateUrl: './purchase-order-lines-read.html',
  host: { class: 'block' },
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PurchaseOrderLinesRead {
  readonly lines = input.required<readonly PurchaseOrderLine[]>();
  readonly currencyScale = input.required<number>();
  readonly seesCost = input.required<boolean>();

  private readonly box = viewChild(ScrollBox);
  protected readonly rows = rowsWhenNarrow(this.box, this.lines);
}
