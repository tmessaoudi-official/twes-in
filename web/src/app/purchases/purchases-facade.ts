// SPDX-License-Identifier: AGPL-3.0-or-later

import { type FormAnswer, LatestRequest, requestState } from '../shared/feedback/request-state';
import { OpenSubject } from '../shared/feedback/open-subject';
import type { ReceiverChoice, ReceiverContact } from '../shared/receivers/receiver';
import { inject, Injectable } from '@angular/core';
import type { PickAsked } from '../shared/form/pick-api';
import { PurchasesApi, PurchasesRefused } from './purchases-api';
import type {
  ProductOption,
  PurchaseOrderInput,
  PurchaseOrderRow,
  PurchaseOrderSearch,
  PurchaseOrderStatusCounts,
  PurchasesError,
  ReceiptInput,
  Receiving,
  VendorOption,
} from './purchases-types';
import { sessionSignal } from '../shared/session/session-data';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** The orders to vendors of the company being worked in, and the order open on screen. */
@Injectable({ providedIn: 'root' })
export class PurchasesFacade {
  private readonly api = inject(PurchasesApi);
  private readonly ordersSignal = sessionSignal<readonly PurchaseOrderRow[]>([]);
  private readonly orderSignal = sessionSignal<PurchaseOrderRow | null>(null);
  private readonly totalSignal = sessionSignal(0);
  private readonly statusCountsSignal = sessionSignal<PurchaseOrderStatusCounts | null>(null);
  private readonly pageRequests = new LatestRequest();
  private readonly countsRequests = new LatestRequest();
  /** The order open on screen: an answer about another one, a toast's « Annuler » included, leaves it alone. */
  private readonly document = new OpenSubject();
  private readonly state = requestState(codeOf);
  private readonly refusedSignal = sessionSignal<string | null>(null);

  readonly orders = this.ordersSignal.asReadonly();
  /** The order open on screen, as the API last answered with it; null while a new one is filled in. */
  readonly order = this.orderSignal.asReadonly();
  /** How many orders the last search found in all, the page shown being one part of them. */
  readonly total = this.totalSignal.asReadonly();
  /** What each status chip of the list would show; null until read, and kept while a new count is on its way. */
  readonly statusCounts = this.statusCountsSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, what a list says in place of its rows; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  readonly readRefusedFilter = this.state.readRefusedFilter;
  /** The field the last step was refused on, when the API named it: `lines[1].quantity`, `vendorId`… */
  readonly refused = this.refusedSignal.asReadonly();
  /** Each field the last step was refused on, with why; empty after a step the API took. */
  readonly refusals = this.state.refusals;

  /**
   * One page of the orders the search finds. Only the latest search's answer is shown: typing sends one search per
   * keystroke and they need not come back in order.
   */
  async loadPage(companyId: string, search: PurchaseOrderSearch): Promise<void> {
    await this.read(() =>
      this.pageRequests.take(
        () => this.api.orders(companyId, search),
        (page) => {
          this.ordersSignal.set(page.rows);
          this.totalSignal.set(page.total);
        },
      ),
    );
  }

  /** The chips' counts for the search, the latest search's answer only, as for its page. */
  async loadStatusCounts(companyId: string, search: PurchaseOrderSearch): Promise<void> {
    await this.read(() =>
      this.countsRequests.take(
        () => this.api.statusCounts(companyId, search),
        (counts) => this.statusCountsSignal.set(counts),
      ),
    );
  }

  /**
   * The few vendors or products a person means while typing, and — by id — exactly the records an open order names. A
   * search that fails answers nothing and says so in `error`, rather than reading as "nothing found".
   */
  async pickVendors(companyId: string, asked: PickAsked): Promise<VendorOption[] | null> {
    return this.pick(() => this.api.pickVendors(companyId, asked));
  }

  async pickProducts(companyId: string, asked: PickAsked): Promise<ProductOption[] | null> {
    return this.pick(() => this.api.pickProducts(companyId, asked));
  }

  /** The number a draft would carry if sent now, or null when it cannot be said; never an error on screen. */
  async nextNumber(companyId: string, id: string): Promise<string | null> {
    try {
      return await this.api.nextNumber(companyId, id);
    } catch {
      // failure-kept: the number is only announced: the order takes its own when it is sent.
      return null;
    }
  }

  /** The order, or nothing for a new one. */
  async loadOrder(companyId: string, id: string | null): Promise<void> {
    await this.read(() =>
      this.document.open(
        id,
        async () => (id === null ? null : this.api.order(companyId, id)),
        (order) => this.orderSignal.set(order),
      ),
    );
  }

  /** Where an order's PDF is downloaded from; its prices are costs, which only a cost reader is answered. */
  pdfUrl(companyId: string, id: string): string {
    return this.api.pdfUrl(companyId, id);
  }

  /** The draft as the API kept it, or null with the reason in `error`. */
  async create(companyId: string, input: PurchaseOrderInput): Promise<PurchaseOrderRow | null> {
    return this.step(null, () => this.api.create(companyId, input));
  }

  async revise(
    companyId: string,
    id: string,
    input: PurchaseOrderInput,
    version: number | null,
  ): Promise<PurchaseOrderRow | null> {
    return this.step(id, () => this.api.revise(companyId, id, input, version));
  }

  /**
   * Saves what is on screen, then sends it: an order never goes to its vendor with content other than the one shown.
   * `revised` is told once the save is kept, whatever sending then answers, so the form stands on what was saved.
   */
  async reviseAndSend(
    companyId: string,
    id: string,
    input: PurchaseOrderInput,
    version: number | null,
    revised: () => void,
  ): Promise<PurchaseOrderRow | null> {
    return this.step(id, async () => {
      // write-steps: the save, whose outcome is kept and told at once, then the sending, whose refusal is the answer.
      await this.document.act(
        id,
        () => this.api.revise(companyId, id, input, version),
        (order) => {
          this.orderSignal.set(order);
          revised();
        },
      );
      return this.api.send(companyId, id);
    });
  }

  async close(companyId: string, id: string): Promise<PurchaseOrderRow | null> {
    return this.step(id, () => this.api.close(companyId, id));
  }

  async cancel(companyId: string, id: string): Promise<PurchaseOrderRow | null> {
    return this.step(id, () => this.api.cancel(companyId, id));
  }

  /** The copy, as a new draft, which is where the person then continues. */
  async duplicate(companyId: string, id: string): Promise<PurchaseOrderRow | null> {
    return this.step(id, () => this.api.duplicate(companyId, id));
  }

  /**
   * Where the order's goods are offered to go, or null with the reason in `error`: the receipt cannot be offered
   * without the places it puts goods in. The screen is busy meanwhile, or a second press would open a second receipt.
   */
  async receiving(companyId: string, id: string): Promise<Receiving | null> {
    this.state.clearError();
    try {
      return await this.state.marked(() => this.api.receiving(companyId, id));
    } catch (error) {
      this.state.fail(error);
      return null;
    }
  }

  /** The order as the receipt left it, or null with the reason in `error` and the line it names in `refused`. */
  async receive(
    companyId: string,
    id: string,
    input: ReceiptInput,
  ): Promise<PurchaseOrderRow | null> {
    // What the receipt did to the products' prices or margins is said from its own answer (`PriceEffects`).
    return this.step(id, () => this.api.receive(companyId, id, input));
  }

  /** Who received a receipt's goods, put right; a refusal is answered for the dialog to say under its field. */
  async correctReceiver(
    companyId: string,
    id: string,
    receiptId: string,
    receivedBy: ReceiverChoice | null,
  ): Promise<FormAnswer<PurchaseOrderRow>> {
    return this.state.writeOrRefuse(
      () => this.shown(id, () => this.api.correctReceiver(companyId, id, receiptId, receivedBy)),
      (error) => (error instanceof PurchasesRefused ? error.refusals : []),
    );
  }

  /** The order with a receipt recorded by mistake cancelled, or null with the reason in `error` and `refusals`. */
  async cancelReceipt(
    companyId: string,
    id: string,
    receiptId: string,
  ): Promise<PurchaseOrderRow | null> {
    return this.step(id, () => this.api.cancelReceipt(companyId, id, receiptId));
  }

  /** The company's members « Reçu par » offers; none when they cannot be read, which the screen says. */
  async receivers(companyId: string): Promise<ReceiverContact[]> {
    return (await this.pick(() => this.api.receivers(companyId))) ?? [];
  }

  clearError(): void {
    this.state.clearError();
    this.refusedSignal.set(null);
  }

  /**
   * A picker's own call: it never marks the screen busy, because a person is typing while it runs. Null when no answer
   * came, which must not read as nothing found.
   */
  private async pick<T>(call: () => Promise<T[]>): Promise<T[] | null> {
    try {
      return await call();
    } catch (error) {
      this.state.fail(error);
      return null;
    }
  }

  private async read(load: () => Promise<unknown>): Promise<void> {
    await this.state.read(load);
  }

  /** A step on the order `id`, null for a new one, whose answer is shown while it is still the one open. */
  private async step(
    id: string | null,
    call: () => Promise<PurchaseOrderRow>,
  ): Promise<PurchaseOrderRow | null> {
    this.refusedSignal.set(null);
    return this.state.writeAnswer(() => this.shown(id, call), {
      failed: (error) => {
        this.refusedSignal.set(error instanceof PurchasesRefused ? error.field : null);
      },
    });
  }

  private shown(
    id: string | null,
    call: () => Promise<PurchaseOrderRow>,
  ): Promise<PurchaseOrderRow> {
    return this.document.act(
      id,
      call,
      (order) => this.orderSignal.set(order),
      (order) => order.id,
    );
  }
}

function codeOf(error: unknown): PurchasesError | UnknownRefusal {
  return error instanceof PurchasesRefused ? error.code : failureOf(error);
}
