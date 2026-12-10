// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { inject, Injectable, Injector } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import type {
  ApiCompaniesCompanyIdvendorsGetCollectionResponse,
  ApiCompaniesCompanyIdvendorsVendorIdpurchasesGetCollectionResponse,
  VendorJsonldVendorRead,
  VendorOptionsVendorOptionsRead,
  VendorVendorRead,
  VendorVendorWriteRecordReviseValidationVendorWriteRecordRevise as VendorVendorRevise,
  VendorVendorWriteValidationVendorWrite as VendorVendorWrite,
} from '../api/types.gen';
import { type ExportFormat, exportAddress } from '../shared/list/export-address';
import { apiRangeKey } from '../shared/list/list-filters';
import type { ListPage } from '../shared/list/list-types';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { formRefusalsIn } from '../shared/form/form-refusals-api';
import {
  VENDOR_CHECK_REASONS,
  type VendorCheckReason,
  type VendorInput,
  type VendorOptions,
  type VendorPurchaseRow,
  type VendorRow,
  type VendorSearch,
  type VendorsError,
} from './vendors-types';
import { stepUpAsked } from '../shared/step-up/step-up-api';
import { isRecordChanged } from '../shared/errors/record-changed';
import { refusedFor } from '../shared/errors/said-already';
import { typedText } from '../shared/form/typed-text';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';

/** Thrown when the API refuses; carries the code the UI translates. */
export class VendorsRefused extends Error {
  constructor(
    readonly code: VendorsError | UnknownRefusal,
    /** Each field a save was refused on, when the API named them. */
    readonly refusals: readonly FieldRefusal[] = [],
  ) {
    super(codeText(code));
  }
}

/** The HTTP edge of the vendors feature: the only code here that knows endpoints and generated types. */
@Injectable({ providedIn: 'root' })
export class VendorsApi {
  private readonly http = inject(HttpClient);
  private readonly injector = inject(Injector);

  /** What the vendor form offers: the company's country and its preset's registration numbers. */
  async options(companyId: string): Promise<VendorOptions> {
    return this.guard(async () =>
      toOptions(
        await firstValueFrom(
          this.http.get<VendorOptionsVendorOptionsRead>(path(companyId, 'vendor-options')),
        ),
      ),
    );
  }

  /** Where the vendors the search finds are downloaded as a file, every page of them. */
  exportUrl(companyId: string, search: VendorSearch, format: ExportFormat): string {
    return exportAddress(companyId, 'vendors', toSearchParams(search), format);
  }

  /** One page of the vendors the search finds, as Hydra carries it: the rows and the total. */
  async vendors(companyId: string, search: VendorSearch): Promise<ListPage<VendorRow>> {
    return this.guard(async () => {
      const page = await firstValueFrom(
        this.http.get<ApiCompaniesCompanyIdvendorsGetCollectionResponse>(
          path(companyId, 'vendors'),
          {
            headers: { Accept: 'application/ld+json' },
            params: toSearchParams(search),
          },
        ),
      );
      if (page.totalItems === undefined)
        throw new Error('A page of vendors came without its total.');
      return { rows: page.member.map(toVendor), total: page.totalItems };
    });
  }

  /** One page of what was bought from a vendor, newest day first, the undated last; 404 without the right to read costs. */
  async purchases(
    companyId: string,
    vendorId: string,
    page: number,
    itemsPerPage: number,
  ): Promise<ListPage<VendorPurchaseRow>> {
    return this.guard(async () => {
      const answer = await firstValueFrom(
        this.http.get<ApiCompaniesCompanyIdvendorsVendorIdpurchasesGetCollectionResponse>(
          `${path(companyId, 'vendors', vendorId)}/purchases`,
          {
            headers: { Accept: 'application/ld+json' },
            params: new HttpParams().set('page', page).set('itemsPerPage', itemsPerPage),
          },
        ),
      );
      if (answer.totalItems === undefined)
        throw new Error('A page of purchases came without its total.');
      return {
        rows: answer.member.map((raw) => ({
          id: raw.id ?? '',
          productId: raw.productId ?? '',
          productReference: raw.productReference ?? '',
          productName: raw.productName ?? '',
          day: raw.purchasedOn ?? null,
          invoice: raw.invoiceNumber ?? null,
          quantity: raw.quantity ?? null,
          unitCost: raw.unitCost ?? '',
        })),
        total: answer.totalItems,
      };
    });
  }

  async vendor(companyId: string, id: string): Promise<VendorRow> {
    return this.guard(async () =>
      toVendor(
        await firstValueFrom(this.http.get<VendorVendorRead>(path(companyId, 'vendors', id))),
      ),
    );
  }

  /** 409 when another vendor of the company has the number; 422 naming the field the API refused. */
  async createVendor(companyId: string, input: VendorInput): Promise<VendorRow> {
    return this.guard(async () =>
      toVendor(
        await firstValueFrom(
          this.http.post<VendorVendorRead>(path(companyId, 'vendors'), toVendorBody(input)),
        ),
      ),
    );
  }

  /** `version` is the one the form was opened at: a later one saved elsewhere answers `record_changed`. */
  async reviseVendor(
    companyId: string,
    id: string,
    input: VendorInput,
    version: number | null,
  ): Promise<VendorRow> {
    const body: VendorVendorRevise = { ...toVendorBody(input), version };
    return this.guard(async () =>
      toVendor(
        await firstValueFrom(this.http.put<VendorVendorRead>(path(companyId, 'vendors', id), body)),
      ),
    );
  }

  private async guard<T>(call: () => Promise<T>): Promise<T> {
    try {
      return await call();
    } catch (error) {
      // Each refused field said under it, its words opened first; a number another vendor has is one of them.
      throw refusedFor(
        error,
        new VendorsRefused(codeOf(error), await formRefusalsIn(this.injector, error)),
      );
    }
  }
}

function codeOf(error: unknown): VendorsError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return failureOf(error);
  }
  // A vendor's IBAN or BIC, set or changed, waits for a recent proof (docs/SPEC.md § 7).
  if (stepUpAsked(error)) return 'step_up_required';
  switch (error.status) {
    case 404:
      return 'not_found';
    case 409:
      return isRecordChanged(error.error) ? 'record_changed' : 'number_taken';
    default:
      return unnamedRefusal(error);
  }
}

const path = (companyId: string, collection: string, id?: string): string =>
  `/api/companies/${encodeURIComponent(companyId)}/${collection}${id === undefined ? '' : `/${encodeURIComponent(id)}`}`;

function toSearchParams(search: VendorSearch): HttpParams {
  let params = new HttpParams().set('page', search.page).set('itemsPerPage', search.itemsPerPage);
  if (typedText(search.q) !== '') params = params.set('q', typedText(search.q));
  if (search.isActive !== null) params = params.set('isActive', search.isActive);
  if (search.toCheck !== null) params = params.set('toCheck', search.toCheck);
  for (const [key, value] of Object.entries(search.intervals)) {
    params = params.set(apiRangeKey(key), value);
  }
  if (search.order !== null)
    params = params.set(`order[${search.order.key}]`, search.order.direction);
  return params;
}

function toVendor(raw: VendorVendorRead | VendorJsonldVendorRead): VendorRow {
  return {
    id: raw.id ?? '',
    // Every read carries it; a 0 would be refused by the API rather than taken for a version.
    version: raw.version ?? 0,
    number: raw.number ?? '',
    name: raw.name ?? '',
    legalName: raw.legalName ?? null,
    identifiers: raw.identifiers ?? {},
    email: raw.email ?? null,
    phone: raw.phone ?? null,
    website: raw.website ?? null,
    address: {
      line1: raw.addressLine1 ?? null,
      line2: raw.addressLine2 ?? null,
      postalCode: raw.postalCode ?? null,
      city: raw.city ?? null,
      countryCode: raw.countryCode ?? null,
    },
    iban: raw.iban ?? null,
    bic: raw.bic ?? null,
    paymentTermsDays: raw.paymentTermsDays ?? null,
    notes: raw.notes ?? null,
    isActive: raw.isActive ?? true,
    defaultExpenseCategoryId: raw.defaultExpenseCategoryId ?? null,
    mergedInto: raw.mergedInto ?? null,
    toCheck: raw.toCheck ?? false,
    checkNote: raw.checkNote ?? null,
    nameDoubtful: raw.nameDoubtful ?? false,
    // A reason this screen does not know is left out rather than shown raw.
    checkReasons: VENDOR_CHECK_REASONS.filter((reason: VendorCheckReason) =>
      (raw.checkReasons ?? []).includes(reason),
    ),
  };
}

function toVendorBody(input: VendorInput): VendorVendorWrite {
  const { address, ...rest } = input;
  return {
    ...rest,
    identifiers: { ...input.identifiers },
    addressLine1: address.line1,
    addressLine2: address.line2,
    postalCode: address.postalCode,
    city: address.city,
    countryCode: address.countryCode,
  };
}

function toOptions(raw: VendorOptionsVendorOptionsRead): VendorOptions {
  return {
    countryCode: raw.countryCode ?? '',
    identifiers: (raw.identifiers ?? []).map((identifier) => ({
      key: identifier.key,
      label: identifier.label,
      pattern: identifier.pattern ?? null,
      ...(identifier.hint ? { hint: identifier.hint } : {}),
    })),
    expenseCategories:
      raw.expenseCategories?.map(({ id, name, active }) => ({ id, name, active })) ?? null,
  };
}

/** The fields a save was refused on, read from a 422's body only. */
