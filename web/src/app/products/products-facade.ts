// SPDX-License-Identifier: AGPL-3.0-or-later

import { LatestRequest, requestState } from '../shared/feedback/request-state';
import { OpenSubject } from '../shared/feedback/open-subject';
import { computed, inject, Injectable } from '@angular/core';
import { CustomFieldsApi, CustomFieldsRefused } from '../shared/custom-fields/custom-fields-api';
import type { CustomFieldDefinition } from '../shared/custom-fields/custom-fields-types';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { SettingsApi, SettingsRefused } from '../shared/settings/settings-api';
import { readPart, unreadOf } from '../shared/errors/read-part';
import { unreadPart, type UnreadPart, type UnknownRefusal } from '../shared/errors/unknown-refusal';
import type { SettingRow } from '../shared/settings/settings-types';
import type { ExportFormat } from '../shared/list/export-address';
import type { PickAsked } from '../shared/form/pick-api';
import { ProductsApi, ProductsRefused } from './products-api';
import { trackingOf, type ReferencePreview, type ReferenceReservation } from './products-types';
import type {
  PricePreviewLine,
  PriceReviewDecision,
  ProductBarcode,
  ProductCategoryInput,
  ProductCategoryRow,
  ProductInput,
  ProductOptions,
  ProductRow,
  ProductSearch,
  ProductsError,
  ProductTracking,
  ProductVendor,
} from './products-types';
import { sessionSignal } from '../shared/session/session-data';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** The products of the company being worked in, their categories, the form's options and the company's fields for products. */
@Injectable({ providedIn: 'root' })
export class ProductsFacade {
  private readonly api = inject(ProductsApi);
  private readonly fields = inject(CustomFieldsApi);
  private readonly settings = inject(SettingsApi);
  private readonly productsSignal = sessionSignal<readonly ProductRow[]>([]);
  private readonly totalSignal = sessionSignal(0);
  private readonly pageRequests = new LatestRequest();
  private readonly contexts = new LatestRequest();
  private readonly categoryReads = new LatestRequest();
  private readonly substitutionReads = new LatestRequest();
  /** The product open on screen: an answer about another one leaves it alone. */
  private readonly record = new OpenSubject();
  private readonly categoriesSignal = sessionSignal<readonly ProductCategoryRow[]>([]);
  private readonly optionsSignal = sessionSignal<ProductOptions | null>(null);
  private readonly customFieldsSignal = sessionSignal<readonly CustomFieldDefinition[]>([]);
  private readonly productSignal = sessionSignal<ProductRow | null>(null);
  private readonly substitutionGroupsSignal = sessionSignal<readonly string[]>([]);
  private readonly defaultUnitCodeSignal = sessionSignal<string | null>(null);
  private readonly defaultTrackingSignal = sessionSignal<ProductTracking>('none');
  private readonly state = requestState(codeOf);
  private readonly unreadPartsSignal = sessionSignal<readonly UnreadPart[]>([]);

  readonly products = this.productsSignal.asReadonly();
  /** How many products the last search found in all, the page shown being one part of them. */
  readonly total = this.totalSignal.asReadonly();
  readonly categories = this.categoriesSignal.asReadonly();
  readonly options = this.optionsSignal.asReadonly();
  /** Every custom field declared for products, retired ones included; screens show the active ones. */
  readonly customFields = this.customFieldsSignal.asReadonly();
  readonly product = this.productSignal.asReadonly();
  /** The names of the substitution groups the company's products carry, which the product form offers. */
  readonly substitutionGroups = this.substitutionGroupsSignal.asReadonly();
  /** The unit code `article.default_unit` resolves to for the company, read with a new product's form. */
  readonly defaultUnitCode = this.defaultUnitCodeSignal.asReadonly();
  /** How `article.traceability` says a new product is followed, read with a new product's form. */
  readonly defaultTracking = this.defaultTrackingSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, what a list says in place of its rows; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  readonly readRefusedFilter = this.state.readRefusedFilter;
  /** The fields the last save was refused on, for the form to say under each. */
  readonly refusals = this.state.refusals;
  /** The parts another read answers that the last load could not read: the screen shows without them, naming each. */
  readonly unreadParts = this.unreadPartsSignal.asReadonly();
  /**
   * Whether the custom fields are unknown: refused and never read for the company, so the form draws none, and a save
   * sends back the values the product was read with, since a field left out of a save is emptied. Fields read before
   * stay drawn, said unread beside them.
   */
  readonly customFieldsUnread = computed(
    () =>
      this.unreadPartsSignal().some((part) => part.unread === 'custom_fields') &&
      this.customFieldsSignal().length === 0,
  );

  /**
   * Whether a new product's defaults (its unit, its tracking) could not be read: the form then offers a guess, so a new
   * product is not created until they are, never on a unit or a tracking nobody chose.
   */
  readonly articleDefaultsUnread = computed(() =>
    this.unreadPartsSignal().some((part) => part.unread === 'article_defaults'),
  );

  /**
   * The few vendors a person means while typing, by id the ones a product names. A search that fails answers nothing
   * and says so in `error`, rather than reading as "no such vendor".
   */
  async pickVendors(companyId: string, asked: PickAsked): Promise<ProductVendor[] | null> {
    // A picker never marks the screen busy, because a person is typing while it runs.
    try {
      return await this.api.pickVendors(companyId, asked);
    } catch (error) {
      this.state.fail(error);
      return null;
    }
  }

  /** What the list screen needs besides its page: the categories and units its rows name, and the custom fields it adds columns for. */
  async loadListContext(companyId: string): Promise<void> {
    await this.read(() =>
      this.contexts.take(
        () =>
          Promise.all([
            this.api.categories(companyId),
            this.api.options(companyId),
            this.customFieldsPart(companyId),
          ]),
        ([categories, options, customFields]) => {
          this.categoriesSignal.set(categories);
          this.optionsSignal.set(options);
          this.customFieldsSignal.set(customFields.value);
          this.unreadPartsSignal.set(unreadOf(customFields));
        },
      ),
    );
  }

  exportUrl(companyId: string, search: ProductSearch, format: ExportFormat): string {
    return this.api.exportUrl(companyId, search, format);
  }

  vendorsExportUrl(companyId: string, search: ProductSearch, format: ExportFormat): string {
    return this.api.vendorsExportUrl(companyId, search, format);
  }

  categoriesExportUrl(companyId: string, format: ExportFormat): string {
    return this.api.categoriesExportUrl(companyId, format);
  }

  /**
   * One page of the products the search finds. Only the latest search's answer is shown: typing sends one search per
   * pause, and an earlier one answering late would otherwise put back rows the words no longer find.
   */
  async loadPage(companyId: string, search: ProductSearch): Promise<void> {
    await this.read(() =>
      this.pageRequests.take(
        () => this.api.products(companyId, search),
        (page) => {
          this.productsSignal.set(page.rows);
          this.totalSignal.set(page.total);
        },
      ),
    );
  }

  async loadCategories(companyId: string): Promise<void> {
    await this.read(() => this.reloadCategories(companyId));
  }

  async loadSubstitutionGroups(companyId: string): Promise<void> {
    await this.read(() =>
      this.substitutionReads.take(
        () => this.api.substitutionGroups(companyId),
        (groups) => this.substitutionGroupsSignal.set(groups),
      ),
    );
  }

  /** What the product form needs: its options, the categories, the fields, and the product unless it is new. */
  async loadProduct(companyId: string, id: string | null): Promise<void> {
    await this.read(() =>
      this.record.open(
        id,
        () =>
          Promise.all([
            this.api.options(companyId),
            this.api.categories(companyId),
            this.customFieldsPart(companyId),
            id === null ? Promise.resolve(null) : this.api.product(companyId, id),
            // Only a new product starts in the company's default unit; an existing one has its own.
            id === null ? this.articleDefaultsPart(companyId) : Promise.resolve(null),
          ]),
        ([options, categories, customFields, product, articles]) => {
          if (articles !== null) {
            this.defaultUnitCodeSignal.set(unitCodeOf(articles.value));
            this.defaultTrackingSignal.set(trackingOfRows(articles.value));
          }
          this.optionsSignal.set(options);
          this.categoriesSignal.set(categories);
          this.customFieldsSignal.set(customFields.value);
          this.unreadPartsSignal.set(
            unreadOf(customFields, ...(articles === null ? [] : [articles])),
          );
          this.productSignal.set(product);
        },
      ),
    );
  }

  /** The product as the API kept it, or null with the reason in `error`. */
  async createProduct(companyId: string, input: ProductInput): Promise<ProductRow | null> {
    return this.save(null, () => this.api.createProduct(companyId, input));
  }

  async reviseProduct(
    companyId: string,
    id: string,
    input: ProductInput,
    version: number | null,
  ): Promise<ProductRow | null> {
    return this.save(id, () => this.api.reviseProduct(companyId, id, input, version));
  }

  /** The product with its moved margin settled, as the API kept it, or null with the reason in `error`. */
  async settlePriceReview(
    companyId: string,
    id: string,
    decision: PriceReviewDecision,
    version: number,
  ): Promise<ProductRow | null> {
    return this.save(id, () => this.api.settlePriceReview(companyId, id, decision, version));
  }

  async createCategory(companyId: string, input: ProductCategoryInput): Promise<boolean> {
    return this.write(
      () => this.api.createCategory(companyId, input),
      () => this.reloadCategories(companyId),
    );
  }

  async reviseCategory(
    companyId: string,
    id: string,
    input: ProductCategoryInput,
    version: number | null,
  ): Promise<boolean> {
    return this.write(
      () => this.api.reviseCategory(companyId, id, input, version),
      () => this.reloadCategories(companyId),
    );
  }

  /**
   * The with-tax figures of a price being typed, the API's refusal when it words why the price cannot be totalled (one
   * whose pack comes to more than an amount holds, which no wait would count), or null when it could not count them (a
   * tax it refuses, the network). Quiet: a preview that fails says so where it is shown, never as the page's error.
   */
  async pricePreview(
    companyId: string,
    unitPriceNet: string,
    taxComponentIds: readonly string[],
    quantities: readonly string[],
  ): Promise<PricePreviewLine[] | FieldRefusal | null> {
    try {
      return await this.api.pricePreview(companyId, unitPriceNet, taxComponentIds, quantities);
    } catch (error) {
      return error instanceof ProductsRefused
        ? (error.refusals.find((refusal) => refusal.reason !== null) ?? null)
        : null;
    }
  }

  /**
   * The reference a new product would be given, filed in that category, or null when the API could not say. Quiet,
   * like the price preview: the field then stays empty, and the save still gives one.
   */
  async referencePreview(
    companyId: string,
    categoryId: string | null,
  ): Promise<ReferencePreview | null> {
    try {
      return await this.api.referencePreview(companyId, categoryId);
    } catch {
      // failure-kept: the field stays empty, and the save gives a reference.
      return null;
    }
  }

  /**
   * The reference taken for a new product's form, or null when it could not be taken. Quiet too: the form then shows
   * the proposal, and the save gives one.
   */
  async reserveReference(
    companyId: string,
    categoryId: string | null,
    reserved: number | null,
  ): Promise<ReferenceReservation | null> {
    try {
      return await this.api.reserveReference(companyId, categoryId, reserved);
    } catch {
      // failure-kept: the field keeps the proposal, and the save gives a reference.
      return null;
    }
  }

  clearError(): void {
    this.state.clearError();
  }

  private async reloadCategories(companyId: string): Promise<void> {
    await this.categoryReads.take(
      () => this.api.categories(companyId),
      (categories) => this.categoriesSignal.set(categories),
    );
  }

  /** The custom fields another feature declares: the product shows without them, and a save sends its values back. */
  private customFieldsPart(companyId: string) {
    return readPart(
      this.fields.list(companyId, 'product'),
      'custom_fields',
      this.customFieldsSignal(),
      (error) => (error instanceof CustomFieldsRefused ? error.code : null),
    );
  }

  /** A new product's defaults from the articles settings: without them it starts with no unit or tracking chosen. */
  private articleDefaultsPart(companyId: string) {
    return readPart(
      this.settings.chain(companyId, 'articles'),
      'article_defaults',
      [] as SettingRow[],
      (error) => (error instanceof SettingsRefused ? error.code : null),
    );
  }

  private async read(load: () => Promise<unknown>): Promise<void> {
    await this.state.read(load);
  }

  /**
   * The codes the codes tab just saved, written into the product this screen holds (the tab saves on its own), with
   * the version they left.
   */
  barcodesSaved(productId: string, barcodes: ProductBarcode[], version: number): void {
    const product = this.productSignal();
    if (product?.id === productId) this.productSignal.set({ ...product, barcodes, version });
  }

  /**
   * The version a write beside the form left (the homes, a reorder point), written into the product this screen holds
   * before that write says it is done: the next one sends it at once, where the product read again a moment later
   * would come too late for a second click. A version read since that is already later stays.
   */
  versionMoved(productId: string, version: number): void {
    const product = this.productSignal();
    if (product?.id === productId && version > product.version)
      this.productSignal.set({ ...product, version });
  }

  /** A write on the product `id`, null for a new one, whose answer is shown while it is still the one open. */
  private async save(
    id: string | null,
    call: () => Promise<ProductRow>,
  ): Promise<ProductRow | null> {
    return this.state.writeAnswer(() =>
      this.record.act(
        id,
        call,
        (product) => this.productSignal.set(product),
        (product) => product.id,
      ),
    );
  }

  private async write(call: () => Promise<unknown>, reload: () => Promise<void>): Promise<boolean> {
    return this.state.write(call, {
      reread: reload,
    });
  }
}

/** The unit code the articles chain resolves, when it names one. */
function unitCodeOf(rows: readonly SettingRow[]): string | null {
  const value = rows.find((row) => row.key === 'article.default_unit')?.value;
  return typeof value === 'string' ? value : null;
}

/** The tracking the articles chain resolves for a new product; none when it names no known one. */
function trackingOfRows(rows: readonly SettingRow[]): ProductTracking {
  const value = rows.find((row) => row.key === 'article.traceability')?.value;
  return typeof value === 'string' ? trackingOf(value) : 'none';
}

/** A part another feature reads for the products (their custom fields, a new one's defaults) refused names that part. */
function codeOf(error: unknown): ProductsError | UnreadPart | UnknownRefusal {
  if (error instanceof CustomFieldsRefused) return unreadPart('custom_fields', error.code);
  if (error instanceof SettingsRefused) return unreadPart('article_defaults', error.code);
  return error instanceof ProductsRefused ? error.code : failureOf(error);
}
