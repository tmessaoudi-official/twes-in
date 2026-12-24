// SPDX-License-Identifier: AGPL-3.0-or-later

import { ChangeDetectionStrategy, Component, DestroyRef, inject, signal } from '@angular/core';
import { CompanyBrand } from '../company/company-brand';
import { TranslatePipe } from '@ngx-translate/core';
import { keepConnected } from '../notifications/live-connection';
import { CustomerDisplay } from '../shared/customer-display/customer-display';
import { LatestRequest } from '../shared/feedback/request-state';
import { FormatFacade } from '../shared/i18n/format-facade';
import { LiveChanges } from '../shared/realtime/live-changes';
import { Session } from '../shared/session/session';
import { SettingsApi } from '../shared/settings/settings-api';
import { typedText } from '../shared/form/typed-text';

/**
 * The customer display (docs/SPEC.md § 7, 2026-09-23 slice 6): a window turned towards the customer, with nothing to
 * press and nothing of the company's own. It shows the line the counter's last scan went onto, one's price taxes
 * included (the shelf's, then the line's own once worked out), and what the sale comes to as typed. Outside the
 * shell, so no menu and no scan card reaches it.
 */
@Component({
  selector: 'app-customer-display-page',
  imports: [CompanyBrand, TranslatePipe],
  templateUrl: './customer-display-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CustomerDisplayPage {
  private readonly format = inject(FormatFacade);
  private readonly settings = inject(SettingsApi);
  private readonly session = inject(Session);
  protected readonly shown = inject(CustomerDisplay).watch(inject(DestroyRef));
  /** The company's « Afficher aussi le prix HT »: the price without tax beside the one with it, never instead. */
  protected readonly showsNet = signal(false);

  private readonly reads = new LatestRequest();

  constructor() {
    // Outside the shell, whose bell holds the connection of every other screen: the window stays open all day.
    keepConnected({ centre: false });
    void this.readShowsNet();
    // No record is shown from the API: only a setting of the company, or of the platform, moves this.
    inject(LiveChanges).reloadOn([], () => this.readShowsNet(), inject(DestroyRef));
  }

  private async readShowsNet(): Promise<void> {
    const companyId = this.session.me()?.company?.id;
    if (companyId === undefined) return;
    try {
      await this.reads.take(
        () => this.settings.chain(companyId, 'articles'),
        (rows) =>
          this.showsNet.set(
            rows.find((row) => row.key === 'article.show_price_excl_tax')?.value === true,
          ),
      );
    } catch {
      // failure-kept: what it last read stands; before any answer, the price with tax alone, which is what the law asks for.
    }
  }

  /** A quantity as the customer counts: the screen's decimal sign, without the zeros the unit's scale pads it with. */
  protected count(value: string): string {
    return this.format.quantity(value);
  }

  protected price(value: string, currency: string): string {
    return typedText(`${this.format.amount(value, null)} ${currency}`);
  }
}
