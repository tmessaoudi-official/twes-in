// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  inject,
  input,
  type OnInit,
} from '@angular/core';
import { LiveChanges } from '../shared/realtime/live-changes';
import { MatButtonModule } from '@angular/material/button';
import { RouterLink } from '@angular/router';
import { TranslatePipe } from '@ngx-translate/core';
import { AmountPipe, DayPipe, QuantityPipe } from '../shared/i18n/format-pipes';
import { PURCHASE_HISTORY_TEXTS } from '../shared/i18n/purchase-history-texts';
import { TextsParts } from '../shared/i18n/texts-part';
import { VendorPurchases } from './vendor-purchases-facade';
import { ReadFailed } from '../shared/feedback/read-failed';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { OpenablePipe } from '../shell/openable-pipe';

/**
 * A vendor's « Achats »: every line the company bought from it, as its past purchases were imported, the newest day
 * first and those of no known day last, each opening its product. It only reads; what a line cost is a cost, so the
 * vendor's screen shows it only to whoever may read costs.
 */
@Component({
  selector: 'app-vendor-purchases',
  imports: [
    OpenablePipe,
    RefusalPipe,
    ReadFailed,
    TranslatePipe,
    RouterLink,
    MatButtonModule,
    AmountPipe,
    DayPipe,
    QuantityPipe,
  ],
  providers: [VendorPurchases],
  templateUrl: './vendor-purchases.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class VendorPurchasesSection implements OnInit {
  private readonly purchases = inject(VendorPurchases);
  private readonly texts = inject(TextsParts);

  readonly companyId = input.required<string>();
  readonly vendorId = input.required<string>();

  protected readonly rows = this.purchases.rows;
  protected readonly total = this.purchases.total;
  protected readonly busy = this.purchases.busy;
  protected readonly error = this.purchases.error;
  protected readonly more = this.purchases.more;

  constructor() {
    // A purchase history imported, undone or put back elsewhere is said as its import alone, and is the only thing that
    // makes a line here: an order received makes none. A vendor merged into this one brings its lines, and a product
    // renamed is named so in each.
    inject(LiveChanges).reloadOn(
      ['import_run', 'vendor', 'product'],
      () => this.purchases.load(this.companyId(), this.vendorId()),
      inject(DestroyRef),
    );
  }

  async ngOnInit(): Promise<void> {
    void this.texts.open(PURCHASE_HISTORY_TEXTS);
    await this.purchases.load(this.companyId(), this.vendorId());
  }

  /** « Réessayer »: the purchases read as on opening. */
  protected readAgain(): void {
    void this.purchases.load(this.companyId(), this.vendorId());
  }

  protected async showMore(): Promise<void> {
    await this.purchases.loadMore(this.companyId(), this.vendorId());
  }
}
