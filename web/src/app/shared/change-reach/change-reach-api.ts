// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { firstValueFrom } from 'rxjs';

/** A kind of document a change reaches, `invoice.draft` or `recurring_invoice.model`, and how many of it. */
export interface ReachedKind {
  readonly kind: string;
  readonly count: number;
}

/**
 * What a change reaches before it is saved: the documents still to be issued, and the recurring ones still to be
 * drafted, that carry a tax the change concerns (`uses`), and, for a regime, those carrying none of a family it now
 * allows (`lacking`). Each kind is told only to a reader who may read it; none reached is left out.
 */
export interface ChangeReachCounts {
  readonly uses: readonly ReachedKind[];
  readonly lacking: readonly ReachedKind[];
}

/** Reads what a tax change, the company's VAT regime or a customer's tax regime would reach; nothing is written. */
@Injectable({ providedIn: 'root' })
export class ChangeReachApi {
  private readonly http = inject(HttpClient);

  ofTax(companyId: string, taxId: string): Promise<ChangeReachCounts> {
    return this.read(`/api/companies/${companyId}/tax-components/${taxId}/uses`);
  }

  ofVatRegime(companyId: string, code: string): Promise<ChangeReachCounts> {
    return this.read(`/api/companies/${companyId}/vat-regimes/${encodeURIComponent(code)}/uses`);
  }

  ofCustomerRegime(
    companyId: string,
    customerId: string,
    code: string,
  ): Promise<ChangeReachCounts> {
    return this.read(
      `/api/companies/${companyId}/customers/${customerId}/tax-regimes/${encodeURIComponent(code)}/uses`,
    );
  }

  private async read(url: string): Promise<ChangeReachCounts> {
    const raw = await firstValueFrom(this.http.get<unknown>(url));
    const body = typeof raw === 'object' && raw !== null ? (raw as Record<string, unknown>) : {};
    return { uses: reached(body['uses']), lacking: reached(body['lacking']) };
  }
}

/** A list the API answered, each entry a kind and a count above zero; anything else is no answer we can say. */
function reached(raw: unknown): ReachedKind[] {
  if (raw === undefined) return [];
  if (!Array.isArray(raw)) throw new Error('The reach of a change is not a list.');
  return raw.map((entry: unknown) => {
    const item =
      typeof entry === 'object' && entry !== null ? (entry as Record<string, unknown>) : {};
    const kind = item['kind'];
    const count = item['count'];
    if (typeof kind !== 'string' || typeof count !== 'number' || !Number.isInteger(count))
      throw new Error('A kind of the reach of a change is unreadable.');
    return { kind, count };
  });
}
