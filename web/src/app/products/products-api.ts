// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { inject, Injectable, Injector } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import type {
  ApiCompaniesCompanyIdproductsGetCollectionResponse,
  ProductCategoryProductCategoryRead,
  ProductJsonldProductRead,
  ProductCategoryProductCategoryWriteRecordReviseValidationProductCategoryWriteRecordRevise as ProductCategoryRevise,
  ProductCategoryProductCategoryWriteValidationProductCategoryWrite as ProductCategoryProductCategoryWrite,
  ProductHomeProductHomeOrderRecordReviseValidationProductHomeOrderRecordRevise,
  ProductHomeProductHomeRead,
  ProductHomeProductHomeWrittenValidationProductHomeOrderRecordRevise,
  ProductReorderPointProductReorderPointRead,
  ProductReorderPointProductReorderPointReadProductReorderPointWrittenValidationProductReorderPointWriteRecordRevise,
  ProductReorderPointProductReorderPointWriteRecordReviseValidationProductReorderPointWriteRecordRevise,
  ProductOptionsProductOptionsRead,
  PricePreviewPricePreviewReadValidationPricePreviewWrite as PricePreviewRead,
  PricePreviewPricePreviewWriteValidationPricePreviewWrite as PricePreviewWrite,
  ProductBarcodeRowJsonldProductRead,
  ProductBarcodeRowProductBarcodesRead,
  ProductBarcodeRowProductRead,
  ProductBarcodesProductBarcodesReadValidationProductBarcodesWriteRecordRevise as ProductBarcodesProductBarcodesRead,
  ProductBarcodesProductBarcodesWriteRecordReviseValidationProductBarcodesWriteRecordRevise as ProductBarcodesProductBarcodesWrite,
  ProductProductRead,
  ProductReferencePreviewProductReferencePreviewRead,
  ProductReferenceReservationProductReferenceReservationReadValidationProductReferenceReservationWrite as ProductReferenceReservationRead,
  ProductProductWriteRecordReviseValidationProductWriteRecordRevise as ProductProductRevise,
  ProductProductWriteValidationProductWrite as ProductProductWrite,
  ProductScanProductScanRead,
  ProductCostChangeProductCostChangeRead,
  ProductPriceReviewProductPriceReviewWriteRecordReviseValidationProductPriceReviewWriteRecordRevise as ProductPriceReviewWrite,
  ProductSubstituteProductSubstituteRead,
  ProductSubstitutionGroupProductSubstitutionGroupRead,
  StockTotalStockTotalRead,
  ProductLabelProductLabelRead,
  ProductVendorPickProductVendorPickRead,
} from '../api/types.gen';
import { isRecordChanged } from '../shared/errors/record-changed';
import { type ExportFormat, exportAddress } from '../shared/list/export-address';
import { type FieldRefusal, refusalsIn, WHOLE_REQUEST } from '../shared/form/field-refusals';
import { formRefusalsIn } from '../shared/form/form-refusals-api';
import { type PickAsked, idQuestions, pickRows } from '../shared/form/pick-api';
import { apiRangeKey } from '../shared/list/list-filters';
import type { ListPage } from '../shared/list/list-types';
import {
  BARCODE_ROLES,
  PRODUCT_CHECK_REASONS,
  PRODUCT_KINDS,
  PRODUCT_TRACKINGS,
  type BarcodesRefusal,
  type LabelledProduct,
  type LineTaxFamily,
  type LineTaxOption,
  type ProductBarcode,
  type ProductCheckReason,
  type ProductCategoryInput,
  type ProductCategoryRow,
  type ProductHomeRow,
  type ProductReorderPointRow,
  type ProductCostChangeRow,
  type ProductSubstituteRow,
  type ProductInput,
  type PricePreviewLine,
  type ProductOptions,
  type ProductRow,
  type ProductScan,
  type ProductSearch,
  type PriceReviewDecision,
  type ProductsError,
  type ProductVendor,
  type ReferencePreview,
  type ReferenceReservation,
  SETTLE_REFUSALS,
} from './products-types';
import { refusedFor } from '../shared/errors/said-already';
import { typedText } from '../shared/form/typed-text';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';

/** Thrown when the API refuses; carries the code the UI translates. */
export class ProductsRefused extends Error {
  constructor(
    readonly code: ProductsError | UnknownRefusal,
    /** Each field a product's save was refused on, when the API named them. */
    readonly refusals: readonly FieldRefusal[] = [],
  ) {
    super(codeText(code));
  }
}

/** A list of codes refused, naming the row at fault so the screen can put the message under it. */
export class BarcodesRefused extends ProductsRefused {
  constructor(readonly refusal: BarcodesRefusal) {
    super(refusal.code);
  }
}

const LINE_TAX_FAMILIES: readonly LineTaxFamily[] = ['vat', 'levy'];

/** The HTTP edge of the products feature: the only code here that knows endpoints and generated types. */
@Injectable({ providedIn: 'root' })
export class ProductsApi {
  private readonly http = inject(HttpClient);
  private readonly injector = inject(Injector);

  /** What the product form offers: the company's currency, active units and active line taxes. */
  async options(companyId: string): Promise<ProductOptions> {
    return this.guard(async () =>
      toOptions(
        await firstValueFrom(
          this.http.get<ProductOptionsProductOptionsRead>(path(companyId, 'product-options')),
        ),
      ),
    );
  }

  /**
   * The few vendors a person means while naming who a product is bought from, or — given ids — exactly those. A person
   * who may not change products, or a company without the vendors module, is answered 404.
   */
  async pickVendors(companyId: string, asked: PickAsked): Promise<ProductVendor[]> {
    return this.guard(async () => {
      const rows = await pickRows<ProductVendorPickProductVendorPickRead>(
        this.http,
        `${path(companyId, 'product-options')}/vendors`,
        asked,
      );
      return rows.map((vendor) => ({
        id: vendor.id ?? '',
        number: vendor.number,
        name: vendor.name,
      }));
    });
  }

  /**
   * How many products switched off the words find, as the list finds them: what a picker reading the active ones says
   * when it offers nothing (`UnofferedProducts`).
   */
  async countDeactivated(companyId: string, words: string): Promise<number> {
    const page = await this.products(companyId, {
      page: 1,
      itemsPerPage: 1,
      q: words,
      kinds: [],
      trackings: [],
      categoryIds: [],
      isActive: false,
      toCheck: null,
      checkReasons: [],
      intervals: {},
      order: null,
    });
    return page.total;
  }

  /** One page of the products the search finds, as Hydra carries it: the rows and the total. */
  async products(companyId: string, search: ProductSearch): Promise<ListPage<ProductRow>> {
    return this.guard(async () => {
      const page = await firstValueFrom(
        this.http.get<ApiCompaniesCompanyIdproductsGetCollectionResponse>(
          path(companyId, 'products'),
          {
            headers: { Accept: 'application/ld+json' },
            params: toSearchParams(search),
          },
        ),
      );
      if (page.totalItems === undefined)
        throw new Error('A page of products came without its total.');
      return { rows: page.member.map(toProduct), total: page.totalItems };
    });
  }

  /** Where the products the search finds are downloaded as a file, every page of them. */
  exportUrl(companyId: string, search: ProductSearch, format: ExportFormat): string {
    return exportAddress(companyId, 'products', toSearchParams(search), format);
  }

  /** Where who each product the search finds is bought from is downloaded as a file, in the columns its import reads. */
  vendorsExportUrl(companyId: string, search: ProductSearch, format: ExportFormat): string {
    return exportAddress(companyId, 'product-vendors', toSearchParams(search), format);
  }

  /** Where the categories are downloaded as a file, in the columns their import reads. */
  categoriesExportUrl(companyId: string, format: ExportFormat): string {
    return exportAddress(companyId, 'product-categories', new HttpParams(), format);
  }

  async product(companyId: string, id: string): Promise<ProductRow> {
    return this.guard(async () =>
      toProduct(
        await firstValueFrom(this.http.get<ProductProductRead>(path(companyId, 'products', id))),
      ),
    );
  }

  /** The labels of the products asked for, in the order asked, each once; a product the company does not hold is left out. */
  async labels(companyId: string, productIds: readonly string[]): Promise<LabelledProduct[]> {
    let params = new HttpParams();
    for (const id of productIds) params = params.append('productId[]', id);
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<ProductLabelProductLabelRead[]>(path(companyId, 'product-labels'), {
            params,
          }),
        )
      ).map((label) => ({
        productId: label.productId,
        reference: label.reference,
        name: label.name,
        codes: label.codes.map((code) => ({ ...code })),
      })),
    );
  }

  /**
   * What `unitPriceNet` comes to with the line taxes `taxComponentIds`, one line per quantity, counted by the API: the
   * price calculator's with-tax figures. Nothing is saved.
   */
  async pricePreview(
    companyId: string,
    unitPriceNet: string,
    taxComponentIds: readonly string[],
    quantities: readonly string[],
  ): Promise<PricePreviewLine[]> {
    const body: PricePreviewWrite = {
      unitPriceNet,
      taxComponentIds: [...taxComponentIds],
      quantities: [...quantities],
    };
    // A refusal names the price it is the price's to change, in a reason the calculator words.
    return this.saving(async () =>
      (
        await firstValueFrom(
          this.http.post<PricePreviewRead>(path(companyId, 'price-preview'), body),
        )
      ).prices.map(({ quantity, net, tax, total }) => ({ quantity, net, tax, total })),
    );
  }

  /**
   * The reference a new product left without one would be given if it were saved now, filed in that category: what
   * the form shows in the field, and whether the company takes it when the form opens. Nothing is taken here.
   */
  async referencePreview(companyId: string, categoryId: string | null): Promise<ReferencePreview> {
    return this.guard(async () => {
      const read = await firstValueFrom(
        this.http.get<ProductReferencePreviewProductReferencePreviewRead>(
          path(companyId, 'product-reference-preview'),
          { params: categoryId === null ? {} : { categoryId } },
        ),
      );
      return { reference: read.reference, reservedOnOpen: read.reservedOnOpen };
    });
  }

  /**
   * Takes the reference a new product's form shows, where the company takes it when the form opens; with the number
   * it reserved already, writes that number in the category's format without taking another.
   */
  async reserveReference(
    companyId: string,
    categoryId: string | null,
    reserved: number | null,
  ): Promise<ReferenceReservation> {
    return this.guard(async () => {
      const taken = await firstValueFrom(
        this.http.post<ProductReferenceReservationRead>(
          path(companyId, 'product-reference-reservations'),
          { categoryId, number: reserved },
        ),
      );
      // The resource's number is nullable as written; an answer always carries the one it took.
      if (taken.number == null) throw new Error('A reservation answers the number it took.');
      return { reference: taken.reference, number: taken.number };
    });
  }

  /**
   * 409 when another product of the company has the reference; 422 naming the field the API refused. A reference
   * left empty is given the next free one of the company's format.
   */
  async createProduct(companyId: string, input: ProductInput): Promise<ProductRow> {
    return this.saving(async () =>
      toProduct(
        await firstValueFrom(
          this.http.post<ProductProductRead>(path(companyId, 'products'), toProductBody(input)),
        ),
      ),
    );
  }

  /** `version` is the one the form was opened at: a later one saved elsewhere answers `record_changed`. */
  async reviseProduct(
    companyId: string,
    id: string,
    input: ProductInput,
    version: number | null,
  ): Promise<ProductRow> {
    const body: ProductProductRevise = { ...toProductBody(input), version };
    return this.saving(async () =>
      toProduct(
        await firstValueFrom(
          this.http.put<ProductProductRead>(path(companyId, 'products', id), body),
        ),
      ),
    );
  }

  /**
   * Settles the margin a receipt's cost moved under the price: `adjust` sets the price that keeps it, `keep` keeps the
   * price, `restore` puts back the price a cost moved away when the price followed it. `version` is the product's as
   * read: one saved since answers `record_changed`, one already settled `settled`, a price moved since it followed
   * `not_restorable`.
   */
  async settlePriceReview(
    companyId: string,
    id: string,
    decision: PriceReviewDecision,
    version: number,
  ): Promise<ProductRow> {
    return this.settling(async () =>
      toProduct(
        await firstValueFrom(
          this.http.post<ProductProductRead>(`${path(companyId, 'products', id)}/price-review`, {
            decision,
            version,
          } satisfies ProductPriceReviewWrite),
        ),
      ),
    );
  }

  /**
   * The product's codes become exactly these (docs/SPEC.md § 7, 2026-09-22 11:05). A code another product holds
   * answers 409 naming the row and that product; a malformed row answers 422 naming it. Both reach the caller as a
   * `BarcodesRefused` carrying the row. `version` is the product's, the one the list was read at: the codes are shown
   * beside the product form, so one saved since answers `record_changed`, and the answer carries the version they left.
   */
  async replaceBarcodes(
    companyId: string,
    productId: string,
    barcodes: readonly ProductBarcode[],
    version: number,
  ): Promise<{ barcodes: ProductBarcode[]; version: number }> {
    const body: ProductBarcodesProductBarcodesWrite = {
      barcodes: barcodes.map((row) => ({ ...row })),
      version,
    };
    try {
      const saved = await firstValueFrom(
        this.http.put<ProductBarcodesProductBarcodesRead>(
          `${path(companyId, 'products', productId)}/barcodes`,
          body,
        ),
      );
      // Every answer carries it; a 0 would be refused by the API rather than taken for a version.
      return { barcodes: (saved.barcodes ?? []).map(toBarcode), version: saved.version ?? 0 };
    } catch (error) {
      throw refusedFor(error, new BarcodesRefused(barcodesRefusal(error)));
    }
  }

  /** What one scan names, sent as it came; null when no product of the company answers to it. */
  async scan(companyId: string, code: string): Promise<ProductScan | null> {
    try {
      const raw = await firstValueFrom(
        this.http.get<ProductScanProductScanRead>(path(companyId, 'product-scan'), {
          params: new HttpParams().set('code', code),
        }),
      );
      return {
        productId: raw.productId,
        reference: raw.reference,
        name: raw.name,
        isActive: raw.isActive,
        code: raw.code,
        role: raw.role,
        quantity: raw.quantity,
        lot: raw.lot ?? null,
        useBy: raw.useBy ?? null,
        serial: raw.serial ?? null,
        unitPriceNet: raw.unitPriceNet,
        unitPriceGross: raw.unitPriceGross,
        priceGross: raw.priceGross,
        mainPhotoId: raw.mainPhotoId ?? null,
      };
    } catch (error) {
      if (error instanceof HttpErrorResponse && error.status === 404) return null;
      throw refusedFor(error, new ProductsRefused(codeOf(error, 'invalid')));
    }
  }

  async categories(companyId: string): Promise<ProductCategoryRow[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<ProductCategoryProductCategoryRead[]>(
            path(companyId, 'product-categories'),
          ),
        )
      ).map(toCategory),
    );
  }

  async createCategory(
    companyId: string,
    input: ProductCategoryInput,
  ): Promise<ProductCategoryRow> {
    const body: ProductCategoryProductCategoryWrite = { ...input };
    return this.saving(
      async () =>
        toCategory(
          await firstValueFrom(
            this.http.post<ProductCategoryProductCategoryRead>(
              path(companyId, 'product-categories'),
              body,
            ),
          ),
        ),
      'invalid',
    );
  }

  /**
   * 422 when the new parent is the category itself or one of its subcategories. `version` is the one the form was
   * opened at: a later one saved elsewhere answers `record_changed`.
   */
  async reviseCategory(
    companyId: string,
    id: string,
    input: ProductCategoryInput,
    version: number | null,
  ): Promise<ProductCategoryRow> {
    const body: ProductCategoryRevise = { ...input, version };
    return this.saving(
      async () =>
        toCategory(
          await firstValueFrom(
            this.http.put<ProductCategoryProductCategoryRead>(
              path(companyId, 'product-categories', id),
              body,
            ),
          ),
        ),
      'invalid',
    );
  }

  /** Where this product normally lives, one entry per establishment that has one (docs/SPEC.md row 101). */
  async homes(companyId: string, productId: string): Promise<ProductHomeRow[]> {
    return this.guard(async () => {
      const rows = await firstValueFrom(
        this.http.get<ProductHomeProductHomeRead[]>(homesPath(companyId, productId)),
      );
      return rows.map(toHome);
    });
  }

  /**
   * One establishment's homes written as a whole list, in order, the first the main one a receipt proposes: the places
   * named are its homes and any it had that are not named stop being homes; an empty list clears them. It answers the
   * product's version the write left; what the screen shows is read again. `version` is the product's, the one the
   * list was read at: a product saved since answers `record_changed`.
   */
  async replaceHomes(
    companyId: string,
    productId: string,
    establishmentId: string,
    locationIds: readonly string[],
    version: number,
  ): Promise<number> {
    const body: ProductHomeProductHomeOrderRecordReviseValidationProductHomeOrderRecordRevise = {
      locationIds: [...locationIds],
      version,
    };
    return this.guard(async () => {
      const written = await firstValueFrom(
        this.http.put<ProductHomeProductHomeWrittenValidationProductHomeOrderRecordRevise>(
          `${homesPath(companyId, productId)}/${encodeURIComponent(establishmentId)}`,
          body,
        ),
      );
      // Every answer carries it; a 0 would be refused by the API rather than taken for a version.
      return written.productVersion ?? 0;
    });
  }

  /** Every establishment of the company with this product's reorder point there, null where it has none. */
  async reorderPoints(companyId: string, productId: string): Promise<ProductReorderPointRow[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<ProductReorderPointProductReorderPointRead[]>(
            reorderPointsPath(companyId, productId),
          ),
        )
      ).map(toReorderPoint),
    );
  }

  /**
   * Sets the product's reorder point in that establishment, changing the one it had there, or with no quantity takes
   * it away (no alert there; one it never had is not an error). It answers the product's version the write left.
   * `version` is the product's, the one the points were read at: a product saved since answers `record_changed`.
   */
  async setReorderPoint(
    companyId: string,
    productId: string,
    establishmentId: string,
    quantity: string | null,
    version: number,
  ): Promise<number> {
    const body: ProductReorderPointProductReorderPointWriteRecordReviseValidationProductReorderPointWriteRecordRevise =
      { quantity, version };
    return this.guard(async () => {
      const written = await firstValueFrom(
        this.http.put<ProductReorderPointProductReorderPointReadProductReorderPointWrittenValidationProductReorderPointWriteRecordRevise>(
          `${reorderPointsPath(companyId, productId)}/${encodeURIComponent(establishmentId)}`,
          body,
        ),
      );
      // Every answer carries it; a 0 would be refused by the API rather than taken for a version.
      return written.productVersion ?? 0;
    });
  }

  /** What the product has cost the company over time, the latest changes first; a 404 for whoever may not read costs. */
  async costHistory(companyId: string, productId: string): Promise<ProductCostChangeRow[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<ProductCostChangeProductCostChangeRead[]>(
            `${path(companyId, 'products', productId)}/cost-history`,
          ),
        )
      ).map((raw) => ({
        id: raw.id ?? '',
        oldCost: raw.oldCost ?? null,
        newCost: raw.newCost ?? null,
        source: raw.source ?? 'edited',
        at: raw.at ?? '',
        purchase:
          raw.vendorId === null || raw.vendorId === undefined
            ? null
            : {
                vendorId: raw.vendorId,
                vendorNumber: raw.vendorNumber ?? '',
                vendorName: raw.vendorName ?? '',
                day: raw.purchasedOn ?? null,
                invoice: raw.invoiceNumber ?? null,
                quantity: raw.quantity ?? null,
              },
      })),
    );
  }

  /** The names of the substitution groups the company's products carry, by name. */
  async substitutionGroups(companyId: string): Promise<string[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<ProductSubstitutionGroupProductSubstitutionGroupRead[]>(
            path(companyId, 'product-substitution-groups'),
          ),
        )
      ).map((raw) => raw.name ?? ''),
    );
  }

  /** The other active products of the product's substitution group, by reference; empty when it has no group. */
  async substitutes(companyId: string, productId: string): Promise<ProductSubstituteRow[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<ProductSubstituteProductSubstituteRead[]>(
            `${path(companyId, 'products', productId)}/substitutes`,
          ),
        )
      ).map((raw) => ({
        id: raw.id ?? '',
        reference: raw.reference ?? '',
        name: raw.name ?? '',
        isActive: raw.isActive ?? true,
        unitPriceNet: raw.unitPriceNet ?? '',
        onHand: null,
      })),
    );
  }

  /**
   * What is on hand of each product asked for, by its id, every location together. A list longer than one question
   * names is asked in questions of `IDS_PER_QUESTION`, one after the other.
   */
  async stockTotals(
    companyId: string,
    productIds: readonly string[],
  ): Promise<Map<string, string>> {
    return this.guard(async () => {
      const totals = new Map<string, string>();
      for (const ids of idQuestions(productIds)) {
        let params = new HttpParams();
        for (const id of ids) params = params.append('productId[]', id);
        const rows = await firstValueFrom(
          this.http.get<StockTotalStockTotalRead[]>(path(companyId, 'stock-totals'), {
            params,
          }),
        );
        for (const row of rows) totals.set(row.productId ?? '', row.quantity ?? '0.000');
      }
      return totals;
    });
  }

  /** A 409 means what the endpoint makes it mean: a reference or a name another row has, or a category in use. */
  private async guard<T>(
    call: () => Promise<T>,
    conflict: ProductsError = 'reference_taken',
  ): Promise<T> {
    try {
      return await call();
    } catch (error) {
      throw refusedFor(error, new ProductsRefused(codeOf(error, conflict)));
    }
  }

  /** A settlement refused: another save in between, or the reason the API gave, nothing left to settle or put back. */
  private async settling<T>(call: () => Promise<T>): Promise<T> {
    try {
      return await call();
    } catch (error) {
      const reason =
        error instanceof HttpErrorResponse && error.status === 409
          ? refusalsIn(error.error).find((refusal) => refusal.field === WHOLE_REQUEST)?.reason
          : undefined;
      const code = SETTLE_REFUSALS.find((known) => known === reason) ?? codeOf(error, null);
      throw refusedFor(error, new ProductsRefused(code, []));
    }
  }

  /** A save whose refusals name the fields of its form: a product's, a category's, their texts opened to say them. */
  private async saving<T>(
    call: () => Promise<T>,
    conflict: ProductsError = 'reference_taken',
  ): Promise<T> {
    try {
      return await call();
    } catch (error) {
      const refusals =
        error instanceof HttpErrorResponse && (error.status === 422 || error.status === 409)
          ? await formRefusalsIn(this.injector, error)
          : [];
      throw refusedFor(error, new ProductsRefused(codeOf(error, conflict), refusals));
    }
  }
}

/** `conflict` is what a 409 giving no reason means to the caller; null where it means nothing known, its code said. */
function codeOf(error: unknown, conflict: ProductsError | null): ProductsError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return failureOf(error);
  }
  switch (error.status) {
    case 404:
      return 'not_found';
    case 409:
      if (isRecordChanged(error.error)) return 'record_changed';
      // A code another product answers to is refused on a save too, and said as the code taken, not the reference.
      return refusalsIn(error.error).some((refusal) => refusal.reason === 'barcode_taken')
        ? 'barcode_taken'
        : (conflict ?? unnamedRefusal(error));
    default:
      return unnamedRefusal(error);
  }
}

const homesPath = (companyId: string, productId: string): string =>
  `${path(companyId, 'products', productId)}/home-locations`;

const reorderPointsPath = (companyId: string, productId: string): string =>
  `${path(companyId, 'products', productId)}/reorder-points`;

function toReorderPoint(raw: ProductReorderPointProductReorderPointRead): ProductReorderPointRow {
  return {
    establishmentId: raw.establishmentId ?? '',
    establishmentCode: raw.establishmentCode ?? '',
    establishmentName: raw.establishmentName ?? '',
    quantity: raw.quantity ?? null,
  };
}

function toHome(raw: ProductHomeProductHomeRead): ProductHomeRow {
  return {
    id: raw.id ?? '',
    establishmentId: raw.establishmentId ?? '',
    establishmentCode: raw.establishmentCode ?? '',
    establishmentName: raw.establishmentName ?? '',
    locationId: raw.locationId ?? '',
    locationCode: raw.locationCode ?? '',
    locationName: raw.locationName ?? '',
    position: raw.position ?? 0,
    main: raw.main ?? false,
  };
}

const path = (companyId: string, collection: string, id?: string): string =>
  `/api/companies/${encodeURIComponent(companyId)}/${collection}${id === undefined ? '' : `/${encodeURIComponent(id)}`}`;

function toSearchParams(search: ProductSearch): HttpParams {
  let params = new HttpParams().set('page', search.page).set('itemsPerPage', search.itemsPerPage);
  if (typedText(search.q) !== '') params = params.set('q', typedText(search.q));
  for (const kind of search.kinds) params = params.append('kind[]', kind);
  for (const tracking of search.trackings) params = params.append('tracking[]', tracking);
  for (const id of search.categoryIds) params = params.append('categoryId[]', id);
  if (search.isActive !== null) params = params.set('isActive', search.isActive);
  if (search.toCheck !== null) params = params.set('toCheck', search.toCheck);
  for (const reason of search.checkReasons) params = params.append('checkReason[]', reason);
  for (const [key, value] of Object.entries(search.intervals)) {
    params = params.set(apiRangeKey(key), value);
  }
  if (search.order !== null)
    params = params.set(`order[${search.order.key}]`, search.order.direction);
  return params;
}

function toProduct(raw: ProductProductRead | ProductJsonldProductRead): ProductRow {
  return {
    id: raw.id ?? '',
    // Every read carries it; a 0 would be refused by the API rather than taken for a version.
    version: raw.version ?? 0,
    reference: raw.reference ?? '',
    name: raw.name ?? '',
    description: raw.description ?? null,
    kind: PRODUCT_KINDS.find((kind) => kind === raw.kind) ?? 'goods',
    unitId: raw.unitId ?? '',
    unitName: raw.unitName ?? '',
    unitPriceNet: raw.unitPriceNet ?? '',
    costPrice: raw.costPrice ?? null,
    unitPriceGross: raw.unitPriceGross ?? null,
    margin: raw.margin ?? null,
    marginPercent: raw.marginPercent ?? null,
    markupPercent: raw.markupPercent ?? null,
    categoryId: raw.categoryId ?? null,
    barcodes: (raw.barcodes ?? []).map(toBarcode),
    defaultTaxComponentIds: (raw.defaultTaxComponentIds ?? []).filter(
      (id): id is string => typeof id === 'string',
    ),
    isActive: raw.isActive ?? true,
    customFields: { ...(raw.customFields ?? {}) },
    tracking: PRODUCT_TRACKINGS.find((tracking) => tracking === raw.tracking) ?? 'none',
    substitutionGroup: raw.substitutionGroup ?? null,
    mainPhotoId: raw.mainPhotoId ?? null,
    mergedInto: raw.mergedInto ?? null,
    priceReview: raw.priceReview ?? null,
    toCheck: raw.toCheck ?? false,
    checkNote: raw.checkNote ?? null,
    zeroPriceIntended: raw.zeroPriceIntended ?? false,
    checkReasons: checkReasonsOf(raw.checkReasons),
    vendorIds: [...(raw.vendorIds ?? [])],
    vendors: (raw.vendors ?? []).map((vendor) => ({
      id: vendor.id,
      number: vendor.number,
      name: vendor.name,
    })),
  };
}

/** The reasons the API named that this screen knows, in its order; an unknown one is left out rather than shown raw. */
function checkReasonsOf(raw: readonly string[] | undefined): ProductCheckReason[] {
  return PRODUCT_CHECK_REASONS.filter((reason) => (raw ?? []).includes(reason));
}

function toProductBody(input: ProductInput): ProductProductWrite {
  return {
    ...input,
    defaultTaxComponentIds: [...input.defaultTaxComponentIds],
    customFields: { ...input.customFields },
    vendorIds: input.vendorIds === null ? null : [...input.vendorIds],
  };
}

function toBarcode(
  raw:
    | ProductBarcodeRowProductRead
    | ProductBarcodeRowJsonldProductRead
    | ProductBarcodeRowProductBarcodesRead,
): ProductBarcode {
  return {
    role: BARCODE_ROLES.find((role) => role === raw.role) ?? 'unit',
    code: raw.code ?? '',
    quantity: raw.quantity ?? 1,
    supplierId: raw.supplierId ?? null,
  };
}

/**
 * What the API said about a list of codes. Its refusals name the row the way it writes fields,
 * `barcodes.<index>.<field>: …` (or `barcodes[<index>].<field>` for a shape the validator refused), and a code another
 * product holds says whose as its `barcode_taken` refusal's `reference` parameter (ProductBarcodesResource).
 */
export function barcodesRefusal(error: unknown): BarcodesRefusal {
  const none: BarcodesRefusal = {
    code: 'network',
    index: null,
    field: null,
    heldBy: null,
    reason: null,
    params: {},
  };
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return { ...none, code: failureOf(error) };
  }
  const body: unknown = error.error;
  const text = JSON.stringify(body ?? '');
  const row = /barcodes(?:\.|\[)(\d+)\]?\.(code|role|quantity|supplierId)/.exec(text);
  const index = row ? Number(row[1]) : null;
  const field = row ? row[2] : null;
  switch (error.status) {
    case 404:
      return { ...none, code: 'not_found' };
    case 409: {
      if (isRecordChanged(body)) return { ...none, code: 'record_changed' };
      const holder = refusalsIn(body).find((refusal) => refusal.reason === 'barcode_taken')?.params[
        'reference'
      ];
      return {
        ...none,
        code: 'barcode_taken',
        index,
        field,
        heldBy: typeof holder === 'string' ? holder : null,
      };
    }
    default: {
      const code = unnamedRefusal(error);
      // An answer naming no value refused names no row either.
      if (code !== 'invalid') return { ...none, code };
      // The row's own refusal, `barcodes.1.quantity` from a rule or `barcodes[1].quantity` from a constraint.
      const named = refusalsIn(body).find((refusal) =>
        /^barcodes(?:\.|\[)\d+\]?\./.test(refusal.field),
      );
      return {
        ...none,
        code: 'invalid',
        index,
        field,
        reason: named?.reason ?? null,
        params: named?.params ?? {},
      };
    }
  }
}

/** A tax of a family a product's line is charged; another is left out. */
function toLineTax(
  tax: NonNullable<ProductOptionsProductOptionsRead['taxes']>[number],
): LineTaxOption[] {
  const family = LINE_TAX_FAMILIES.find((known) => known === tax.family);
  return family === undefined
    ? []
    : [{ id: tax.id, code: tax.code, name: tax.name, family, isDefault: tax.isDefault }];
}

function toOptions(raw: ProductOptionsProductOptionsRead): ProductOptions {
  return {
    currency: raw.currency ?? '',
    currencyScale: raw.currencyScale ?? 2,
    units: (raw.units ?? []).map((unit) => ({
      id: unit.id,
      code: unit.code,
      name: unit.name,
      decimals: unit.decimals,
    })),
    taxes: (raw.taxes ?? []).flatMap(toLineTax),
    retiredTaxes: (raw.retiredTaxes ?? []).flatMap(toLineTax),
    photosPerProduct: raw.photosPerProduct ?? 0,
    photoMaxBytes: raw.photoMaxBytes ?? 0,
    checkReasons: checkReasonsOf(raw.checkReasons),
  };
}

function toCategory(raw: ProductCategoryProductCategoryRead): ProductCategoryRow {
  return {
    id: raw.id ?? '',
    name: raw.name ?? '',
    parentId: raw.parentId ?? null,
    productCount: raw.productCount ?? 0,
    childCount: raw.childCount ?? 0,
    offersDelete: raw.offersDelete ?? false,
    // Every read carries it; a 0 would be refused by the API rather than taken for a version.
    version: raw.version ?? 0,
  };
}
