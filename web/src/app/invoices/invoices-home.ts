// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  inject,
  untracked,
} from '@angular/core';
import { MatCardModule } from '@angular/material/card';
import { RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { formatMonth } from '../shared/i18n/format';
import { FormatFacade } from '../shared/i18n/format-facade';
import { AmountPipe, RatePipe } from '../shared/i18n/format-pipes';
import { readFailureOf } from '../shared/errors/unknown-refusal';
import { LiveChanges } from '../shared/realtime/live-changes';
import { withSessionKinds } from '../shared/session/session-kinds';
import { KpiTile } from '../shared/ui/kpi-tile';
import { versus } from '../shared/ui/versus';
import { agingBars, agingLabel, chaseDue, collectedBars, initials } from './invoice-summary-view';
import { InvoicesFacade } from './invoices-facade';
import type { AgingBucket } from './invoices-types';
import { PanelFailed } from '../shared/feedback/panel-failed';

/**
 * Each aging bucket's colour, from the theme's status tokens: the later, the warmer, by its rank, the open bracket past
 * the last bound always the worst, however many brackets the company's bounds make.
 */
const AGING_COLOURS: Readonly<Record<AgingBucket, string>> = {
  not_due: 'var(--twes-status-info-dot)',
  late_1: 'var(--twes-status-warning-dot)',
  late_2: 'var(--twes-status-purple-dot)',
  late_3: 'var(--twes-status-danger-dot)',
  late_last: 'var(--twes-aging-worst)',
};

/**
 * The invoices module's panel on the home page (docs/SPEC.md § 8 row 35): what is still to collect and how much of it
 * is late, what came in this month, the VAT its invoices charged this month (« TVA collectée »), the invoices to chase
 * and six months of payments.
 * Every figure is the API's; the page only lays them out.
 */
@Component({
  selector: 'app-invoices-home',
  imports: [PanelFailed, MatCardModule, RouterLink, TranslatePipe, AmountPipe, KpiTile, RatePipe],
  templateUrl: './invoices-home.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class InvoicesHome {
  private readonly facade = inject(InvoicesFacade);
  private readonly auth = inject(AuthFacade);
  private readonly format = inject(FormatFacade);

  protected readonly summary = this.facade.summary;
  /** Why the last request failed, said over the figures it read before. */
  protected readonly failed = computed(() => readFailureOf(this.facade.error()));
  private readonly companyId = computed(() => this.auth.me()?.company?.id ?? null);

  protected readonly month = computed(() => {
    const summary = this.summary();
    return summary === null ? '' : formatMonth(summary.today, this.format.locale());
  });
  protected readonly thisMonth = computed(() => this.summary()?.collectedMonth ?? '0');
  protected readonly collectedVersus = computed(() => {
    const s = this.summary();
    return s === null ? null : versus(s.collectedMonth, s.collectedLastMonth);
  });
  protected readonly invoicedVersus = computed(() => {
    const s = this.summary();
    return s === null ? null : versus(s.invoicedMonth, s.invoicedLastMonth);
  });
  /** A company that has never had a withholding is shown no card for it: a figure with nothing behind it is left out. */
  protected readonly withholds = computed(() => {
    const s = this.summary();
    return s !== null && /[1-9]/.test(s.withheldMonth + s.withheldLastMonth);
  });
  protected readonly withheldVersus = computed(() => {
    const s = this.summary();
    return s === null ? null : versus(s.withheldMonth, s.withheldLastMonth);
  });
  protected readonly marginVersus = computed(() => {
    const s = this.summary();
    return s?.margin == null || s.marginLastMonth == null
      ? null
      : versus(s.margin, s.marginLastMonth);
  });
  protected readonly bars = computed(() =>
    collectedBars(this.summary()?.collected ?? [], this.format.locale()),
  );
  protected readonly aging = computed(() =>
    agingBars(this.summary()?.aging ?? []).map((bar) => ({
      ...bar,
      colour: AGING_COLOURS[bar.bucket],
      label: agingLabel(bar.bucket),
    })),
  );
  protected readonly chase = computed(() =>
    (this.summary()?.toChase ?? []).map((row) => ({
      ...row,
      due: chaseDue(row.daysLate),
      initials: initials(row.customerName),
    })),
  );

  constructor() {
    effect(() => {
      const companyId = this.companyId();
      if (companyId !== null) {
        untracked(() => void this.facade.loadSummary(companyId));
      }
    });
    // A payment, a credit note or an invoice issued by a colleague moves what is to collect and to chase at once
    // (payments are recorded as `invoice`), and a customer renamed changes a line to chase. The margin is the API's
    // only for a reader of costs, so a role or membership changed reads it again too, and the overdue bar's brackets are
    // the company's settings.
    inject(LiveChanges).reloadOn(
      withSessionKinds(['invoice', 'customer', 'setting']),
      () => this.retry(),
      inject(DestroyRef),
    );
  }

  /** Reads the summary again: on a live change, or from the error line when it could not be read. */
  protected async retry(): Promise<void> {
    const companyId = this.companyId();
    if (companyId !== null) await this.facade.loadSummary(companyId);
  }
}
