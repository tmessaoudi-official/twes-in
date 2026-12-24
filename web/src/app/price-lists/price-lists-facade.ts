// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { CustomersApi, CustomersRefused } from '../customers/customers-api';
import { readPart, unreadOf } from '../shared/errors/read-part';
import { orNone, sessionLeft } from '../shared/errors/said-already';
import { unreadPart, type UnreadPart, type UnknownRefusal } from '../shared/errors/unknown-refusal';
import type { CustomerGroupRow } from '../customers/customers-types';
import { ProductsApi } from '../products/products-api';
import { LatestRequest, requestState } from '../shared/feedback/request-state';
import type { PickOption } from '../shared/form/pick-field';
import { PriceListsApi, PriceListsRefused } from './price-lists-api';
import type { ProductFigures } from './price-lists-figures';
import type { PriceListInput, PriceListRow, PriceListsError } from './price-lists-types';
import { sessionSignal } from '../shared/session/session-data';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/**
 * How many products or customers a picker offers for the words typed: as many as the documents' pickers offer unless
 * the operator says otherwise (`app.pickers.shown`), which only the API reads.
 */
const PICK_SIZE = 20;

/** How many products are asked for at once: each is a request of its own, and a list may hold any number of them. */
const FIGURES_AT_ONCE = 100;

/** The price lists of the company being worked in, the customer groups they can be for, and the pickers an editor uses. */
@Injectable({ providedIn: 'root' })
export class PriceListsFacade {
  private readonly api = inject(PriceListsApi);
  private readonly products = inject(ProductsApi);
  private readonly customers = inject(CustomersApi);
  private readonly listsSignal = sessionSignal<readonly PriceListRow[]>([]);
  private readonly groupsSignal = sessionSignal<readonly CustomerGroupRow[]>([]);
  private readonly figuresSignal = sessionSignal<ReadonlyMap<string, ProductFigures>>(new Map());
  private readonly unreadPartsSignal = sessionSignal<readonly UnreadPart[]>([]);
  private readonly state = requestState<PriceListsError | UnreadPart | UnknownRefusal>((error) => {
    if (error instanceof CustomersRefused) return unreadPart('customer_groups', error.code);
    return error instanceof PriceListsRefused ? error.code : failureOf(error);
  });
  private readonly listReads = new LatestRequest();
  private readonly contexts = new LatestRequest();
  private readonly openings = new LatestRequest();
  private readonly rereads = new LatestRequest();
  private readonly figureReads = new LatestRequest();

  readonly lists = this.listsSignal.asReadonly();
  readonly groups = this.groupsSignal.asReadonly();
  /** The price and cost of each product seen so far, which a row's price is read beside. */
  readonly figures = this.figuresSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, what a list says in place of its rows; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  /** The fields the last save was refused on, for the editor to say under each. */
  readonly refusals = this.state.refusals;
  /** The customer groups, when they could not be read: the lists still show, a group-scoped one keeping its group. */
  readonly unreadParts = this.unreadPartsSignal.asReadonly();

  async load(companyId: string): Promise<void> {
    await this.state.read(() => {
      const latest = this.listReads.next();
      return this.contexts.take(
        () =>
          Promise.all([
            this.api.list(companyId),
            readPart(
              this.customers.groups(companyId),
              'customer_groups',
              this.groupsSignal(),
              (error) => (error instanceof CustomersRefused ? error.code : null),
            ),
          ]),
        ([lists, groups]) => {
          if (latest()) this.listsSignal.set(lists);
          this.groupsSignal.set(groups.value);
          this.unreadPartsSignal.set(unreadOf(groups));
        },
      );
    });
  }

  /** The list with its prices, or null when it could not be read. */
  async open(companyId: string, id: string): Promise<PriceListRow | null> {
    return this.one(this.openings, companyId, id);
  }

  /** The open list read again; it never drops another one being opened at that moment. */
  async openAgain(companyId: string, id: string): Promise<PriceListRow | null> {
    return this.one(this.rereads, companyId, id);
  }

  /** Null when it could not be read, or when another was asked for since, whose own answer comes. */
  private async one(
    asked: LatestRequest,
    companyId: string,
    id: string,
  ): Promise<PriceListRow | null> {
    let found: PriceListRow | null = null;
    await this.state.read(() =>
      asked.take(
        () => this.api.get(companyId, id),
        (row) => (found = row),
      ),
    );
    return found;
  }

  async create(companyId: string, input: PriceListInput): Promise<boolean> {
    return this.write(companyId, () => this.api.create(companyId, input));
  }

  /**
   * Saves the list on the version it was opened at. `changed` is a list saved since, which the page reads again and
   * says rather than keeping it as a refusal.
   */
  async revise(
    companyId: string,
    id: string,
    input: PriceListInput,
    version: number,
  ): Promise<'saved' | 'refused' | 'changed'> {
    if (await this.write(companyId, () => this.api.revise(companyId, id, input, version))) {
      return 'saved';
    }
    if (this.state.error() !== 'record_changed') return 'refused';
    this.state.clearError();
    return 'changed';
  }

  clearError(): void {
    this.state.clearError();
  }

  /** How many products switched off the words find, which the product picker leaves out. */
  deactivatedProducts(companyId: string, words: string): Promise<number> {
    return this.products.countDeactivated(companyId, words);
  }

  /** The few products the words name, as a picker shows them. */
  async pickProducts(companyId: string, words: string): Promise<PickOption[]> {
    const page = await this.products.products(companyId, {
      page: 1,
      itemsPerPage: PICK_SIZE,
      q: words,
      kinds: [],
      trackings: [],
      categoryIds: [],
      isActive: true,
      toCheck: null,
      checkReasons: [],
      intervals: {},
      order: null,
    });
    this.remember(page.rows);
    return page.rows.map((row) => ({ id: row.id, code: row.reference, name: row.name }));
  }

  /**
   * The figures of the products a list holds, read as they are now, one request a product; those read before stay shown
   * until then, and a product that was never read and cannot be shows none.
   */
  async loadFigures(companyId: string, productIds: readonly string[]): Promise<void> {
    const wanted = [...new Set(productIds)];
    const latest = this.figureReads.next();
    try {
      for (let at = 0; at < wanted.length; at += FIGURES_AT_ONCE) {
        const read = await Promise.all(
          wanted
            .slice(at, at + FIGURES_AT_ONCE)
            // failure-kept: a product that cannot be read shows no figures; the list itself is read.
            .map((id) => orNone(this.products.product(companyId, id))),
        );
        // Asked again since, for another list or after a change: what this one read may be older.
        if (!latest()) return;
        this.remember(read.filter((row): row is NonNullable<typeof row> => row !== null));
      }
    } catch (error) {
      // The session moved while they were read: the figures answered before it belong to the company left, and a cost
      // kept here would show to the next person on this browser, whatever they may read.
      if (sessionLeft(error)) return;
      throw error;
    }
  }

  private remember(
    rows: readonly { id: string; unitPriceNet: string; costPrice: string | null }[],
  ): void {
    this.figuresSignal.update((known) => {
      const next = new Map(known);
      for (const row of rows) {
        next.set(row.id, { unitPriceNet: row.unitPriceNet, costPrice: row.costPrice });
      }
      return next;
    });
  }

  /** The few customers the words name, as a picker shows them. */
  async pickCustomers(companyId: string, words: string): Promise<PickOption[]> {
    const page = await this.customers.customers(companyId, {
      page: 1,
      itemsPerPage: PICK_SIZE,
      q: words,
      kinds: [],
      groupIds: [],
      regimes: [],
      isActive: true,
      toCheck: null,
      intervals: {},
      order: null,
    });
    return page.rows.map((row) => ({ id: row.id, code: row.number, name: row.name }));
  }

  /** The customers the ids name, for a list already for one; one that cannot be read is left out. */
  async pickCustomerIds(companyId: string, ids: readonly string[]): Promise<PickOption[]> {
    const found: PickOption[] = [];
    for (const id of ids) {
      try {
        const row = await this.customers.customer(companyId, id);
        found.push({ id: row.id, code: row.number, name: row.name });
      } catch {
        // failure-kept: A customer it can no longer name is shown by its absence, never by failing the list's own screen.
      }
    }
    return found;
  }

  /** A write, then the lists read again, since a save moves a list's price count. */
  private async write(companyId: string, call: () => Promise<unknown>): Promise<boolean> {
    return this.state.write(call, {
      reread: () =>
        this.listReads.take(
          () => this.api.list(companyId),
          (lists) => this.listsSignal.set(lists),
        ),
    });
  }
}
