// SPDX-License-Identifier: AGPL-3.0-or-later

import { requestState } from '../../shared/feedback/request-state';
import { OpenSubject } from '../../shared/feedback/open-subject';
import { computed, inject, Injectable, signal } from '@angular/core';
import { InventoryApi, InventoryRefused } from '../../inventory/inventory-api';
import { readPart, unreadOf } from '../../shared/errors/read-part';
import {
  unreadPart,
  type UnreadPart,
  type UnknownRefusal,
} from '../../shared/errors/unknown-refusal';
import { failureOf } from '../../shared/errors/unknown-refusal-api';
import type { StockLocationRow } from '../../inventory/inventory-types';
import { ProductsApi, ProductsRefused } from '../products-api';
import { ProductsFacade } from '../products-facade';
import { appended, groupByEstablishment, moved, without } from './product-home-order';
import type { ProductHomeRow, ProductsError } from '../products-types';

/** A homes write: saved, refused with the reason kept, or refused as made over a product saved since. */
export type HomesWrite = 'saved' | 'refused' | 'changed';

/**
 * Where one product normally lives, per establishment (docs/SPEC.md row 101), with the locations it may be given.
 *
 * Its own facade rather than a corner of `ProductsFacade`, as the defaults tab has its own: a tab that fails to load
 * or is saving says so about itself, instead of putting the whole product screen in an error nobody asked about.
 *
 * It reads the warehouse through the inventory ADAPTER, not that feature's facade: what is needed is the list of
 * locations, not the state of the stock screens, and sharing their signals would have this tab reload whenever a
 * movement was recorded elsewhere.
 */
@Injectable()
export class ProductHomes {
  private readonly api = inject(ProductsApi);
  private readonly stock = inject(InventoryApi);
  private readonly products = inject(ProductsFacade);
  private readonly homesSignal = signal<readonly ProductHomeRow[]>([]);
  private readonly locationsSignal = signal<readonly StockLocationRow[]>([]);
  private readonly unreadPartsSignal = signal<readonly UnreadPart[]>([]);
  // The stock locations a home is chosen from are the stock's to read: their refusal names them, never the product.
  private readonly state = requestState<ProductsError | UnreadPart | UnknownRefusal>((error) =>
    error instanceof InventoryRefused
      ? unreadPart('stock_locations', error.code)
      : error instanceof ProductsRefused
        ? error.code
        : failureOf(error),
  );
  /** The product whose homes are held, one after the other on the same page. */
  private readonly product = new OpenSubject(() => this.homesSignal.set([]));

  readonly homes = this.homesSignal.asReadonly();
  readonly locations = this.locationsSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, which « Réessayer » answers; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  /** The locations, when the stock could not read them: the homes still show, and none can be added until a reload. */
  readonly unreadParts = this.unreadPartsSignal.asReadonly();

  /** The establishments this product is already at home in, so a second home there is offered as a move, not a duplicate. */
  readonly establishmentsAtHome = computed(
    () => new Set(this.homesSignal().map((home) => home.establishmentId)),
  );

  async load(companyId: string, productId: string): Promise<void> {
    await this.state.read(() =>
      this.product.open(
        productId,
        () =>
          Promise.all([
            this.api.homes(companyId, productId),
            readPart(
              this.stock.locations(companyId),
              'stock_locations',
              this.locationsSignal(),
              (error) => (error instanceof InventoryRefused ? error.code : null),
            ),
          ]),
        ([homes, locations]) => {
          this.homesSignal.set(homes);
          this.locationsSignal.set(locations.value);
          this.unreadPartsSignal.set(unreadOf(locations));
        },
      ),
    );
  }

  /** Where it lives, establishment by establishment, each in its order: the first of each is the main home. */
  readonly groups = computed(() => groupByEstablishment(this.homesSignal()));

  /**
   * A home added after the others of its establishment, which a location knows; its first one is the main one. Every
   * write names the product's version the homes were read at: they are shown beside the product form and move it.
   */
  async add(
    companyId: string,
    productId: string,
    locationId: string,
    version: number,
  ): Promise<HomesWrite> {
    const place = this.locationsSignal().find((location) => location.id === locationId);
    if (place === undefined) {
      // refusal-answer: none, the place was refused here before anything was sent.
      this.state.fail(new ProductsRefused('invalid'));
      return 'refused';
    }
    return this.write(companyId, productId, place.establishmentId, version, (ids) =>
      appended(ids, locationId),
    );
  }

  /** A home one step towards the main end (−1) or away from it (1) in its own establishment. */
  async move(
    companyId: string,
    productId: string,
    home: ProductHomeRow,
    step: -1 | 1,
    version: number,
  ): Promise<HomesWrite> {
    return this.write(companyId, productId, home.establishmentId, version, (ids) =>
      moved(ids, home.locationId, step),
    );
  }

  /** A place stops being a home; the last one of an establishment clears it, the API having no empty list. */
  async remove(
    companyId: string,
    productId: string,
    home: ProductHomeRow,
    version: number,
  ): Promise<HomesWrite> {
    return this.write(companyId, productId, home.establishmentId, version, (ids) =>
      without(ids, home.locationId),
    );
  }

  /**
   * A home taken off, put back where it stood in its establishment's order: the main one is the main one again. Its
   * toast outlives the tab, so with another product open the list is that home's own product's, read from the API: the
   * places held are the other's.
   */
  async putBack(
    companyId: string,
    productId: string,
    home: ProductHomeRow,
    version: number,
  ): Promise<HomesWrite> {
    let homes = this.homesSignal();
    if (!this.product.isOpen(productId)) {
      try {
        homes = await this.api.homes(companyId, productId);
      } catch (error) {
        this.state.fail(error);
        return 'refused';
      }
    }
    return this.write(
      companyId,
      productId,
      home.establishmentId,
      version,
      (ids) =>
        ids.includes(home.locationId)
          ? ids
          : [...ids.slice(0, home.position), home.locationId, ...ids.slice(home.position)],
      homes,
    );
  }

  clearError(): void {
    this.state.clearError();
  }

  /**
   * The establishment's homes as a new list, written whole (an empty one clears them) and read again: the API keeps
   * the order. The version the write left is the product's before this says it is done, so a click straight after
   * sends it. A product saved since refuses the list and the homes are read again, which the product page says as it
   * reads the product again.
   */
  private async write(
    companyId: string,
    productId: string,
    establishmentId: string,
    version: number,
    change: (ids: readonly string[]) => readonly string[],
    homes: readonly ProductHomeRow[] = this.homesSignal(),
  ): Promise<HomesWrite> {
    const ids = change(placesOf(homes, establishmentId));
    const read = () =>
      this.product.again(
        productId,
        () => this.api.homes(companyId, productId),
        (now) => this.homesSignal.set(now),
      );
    const left = await this.state.writeAnswer(
      () => this.api.replaceHomes(companyId, productId, establishmentId, ids, version),
      {
        reread: (moved) => {
          this.products.versionMoved(productId, moved);
          return read();
        },
      },
    );
    if (left !== null) return 'saved';
    if (this.state.error() !== 'record_changed') return 'refused';
    this.state.clearError();
    const answered = await this.state.read(read);
    // Sent again after its answer was lost, the list met the version its own first send moved on: the establishment's
    // homes being the list sent, in its order, it is this write, which the product page takes as saved beside its form.
    const now = placesOf(this.homesSignal(), establishmentId);
    if (answered && now.length === ids.length && now.every((id, at) => id === ids[at]))
      return 'saved';
    return 'changed';
  }
}

/** The establishment's places in the order it holds them. */
function placesOf(homes: readonly ProductHomeRow[], establishmentId: string): string[] {
  const own = groupByEstablishment(homes).find(
    (group) => group.establishmentId === establishmentId,
  );
  return (own?.homes ?? []).map((home) => home.locationId);
}
