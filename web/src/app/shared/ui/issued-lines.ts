// SPDX-License-Identifier: AGPL-3.0-or-later

import { NgTemplateOutlet } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, input, viewChild } from '@angular/core';
import { TranslatePipe } from '@ngx-translate/core';
import { typedText } from '../form/typed-text';
import { AmountPipe, QuantityPipe, RatePipe } from '../i18n/format-pipes';
import { rowsWhenNarrow, ScrollBox } from './scroll-box';

/** A word said of a line beside what it sells: its text, and what the text interpolates. */
export interface LineNote {
  readonly key: string;
  readonly params?: Record<string, string>;
}

/** One line of an issued document, as it is read: plain values, the words already chosen. */
export interface IssuedLine {
  readonly description: string;
  /** The product's reference, when the line names one. */
  readonly reference: string | null;
  /** The lot or serial the line sold or handed over. */
  readonly lot: string | null;
  /** Translation keys of what else is said about the line (taken from a delivery note, back in stock). */
  readonly notes: readonly LineNote[];
  /** A decimal string. */
  readonly quantity: string;
  /** The decimals the line's unit counts, or `null` to show the quantity as it came. */
  readonly quantityScale: number | null;
  readonly unit: string;
  /** A decimal string, shown at the currency's scale. */
  readonly unitPrice: string;
  /** A percentage as a decimal string; `null` or zero is no discount. */
  readonly discountRate: string | null;
  /** The discount as an amount off the whole line, in place of a rate; `null` or zero is none. */
  readonly discountAmount: string | null;
  /** The line's taxes, named. */
  readonly taxes: string;
  /** The line's net as last saved. */
  readonly net: string | null;
}

/**
 * The lines of a document that can no longer change, as the PDF lays them out: a document issued or validated is
 * read, so its lines are values in a table, not fields drawn disabled (audit 2026-10-06 V-6). On a phone, and
 * wherever the table would be cut, each line is an entry of a list, what it is and its net first and its figures on
 * one line under them. A discount or net column shows only when
 * one line has one.
 */
@Component({
  selector: 'app-issued-lines',
  imports: [NgTemplateOutlet, TranslatePipe, AmountPipe, QuantityPipe, RatePipe, ScrollBox],
  templateUrl: './issued-lines.html',
  host: { class: 'block' },
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class IssuedLines {
  readonly lines = input.required<readonly IssuedLine[]>();
  readonly currencyScale = input.required<number>();
  readonly testId = input.required<string>();
  /** What the lines are called on the page, in the reader's language. */
  readonly name = input.required<string>();

  private readonly box = viewChild(ScrollBox);
  protected readonly rows = rowsWhenNarrow(this.box, this.lines);
  protected readonly discounted = computed(() =>
    this.lines().some((line) => this.discountOf(line) !== null || this.amountOffOf(line) !== null),
  );
  protected readonly withNet = computed(() => this.lines().some((line) => line.net !== null));

  /** The line's discount rate, or `null` when it takes none. */
  protected discountOf(line: IssuedLine): string | null {
    const rate = typedText(line.discountRate ?? '');
    if (rate === '' || Number(rate) === 0) return null;
    return rate;
  }

  /** The amount the line's discount takes off, or `null` when it is given as a rate or takes none. */
  protected amountOffOf(line: IssuedLine): string | null {
    const amount = typedText(line.discountAmount ?? '');
    return amount === '' || /^[0.]+$/.test(amount) ? null : amount;
  }
}
