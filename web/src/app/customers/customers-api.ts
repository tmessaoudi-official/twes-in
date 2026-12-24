// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { exportAddress, type ExportFormat } from '../shared/list/export-address';
import { inject, Injectable, Injector } from '@angular/core';
import { formRefusalsIn } from '../shared/form/form-refusals-api';
import { firstValueFrom } from 'rxjs';
import { apiRangeKey } from '../shared/list/list-filters';
import type { ListPage } from '../shared/list/list-types';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { isRecordChanged } from '../shared/errors/record-changed';
import type {
  ApiCompaniesCompanyIdcustomersGetCollectionResponse,
  ContactContactRead,
  ContactContactWriteRecordReviseValidationContactWriteRecordRevise as ContactContactRevise,
  ContactContactWriteValidationContactWrite as ContactContactWrite,
  CustomerCustomerRead,
  CustomerCustomerWriteValidationCustomerWrite as CustomerCustomerWrite,
  CustomerCustomerWriteRecordReviseValidationCustomerWriteRecordRevise as CustomerCustomerRevise,
  CustomerJsonldCustomerRead,
  CustomerGroupCustomerGroupRead,
  CustomerGroupCustomerGroupWriteRecordReviseValidationCustomerGroupWriteRecordRevise as CustomerGroupRevise,
  CustomerGroupCustomerGroupWriteValidationCustomerGroupWrite as CustomerGroupCustomerGroupWrite,
  CustomerOptionsCustomerOptionsRead,
  CustomerStatementCustomerStatementRead,
  CustomerAccountCustomerAccountRead,
} from '../api/types.gen';
import {
  CUSTOMER_CHECK_REASONS,
  CUSTOMER_KINDS,
  type ContactInput,
  type ContactRow,
  type CustomerAddress,
  type CustomerGroupInput,
  type CustomerGroupRow,
  type CustomerInput,
  type CustomerOptions,
  type CustomerRow,
  type CustomerSearch,
  type CustomersError,
  type CustomerAccount,
  type CustomerStatement,
  type StatementKind,
  type TaxFamily,
  type TaxOption,
} from './customers-types';
import { refusedFor } from '../shared/errors/said-already';
import { typedText } from '../shared/form/typed-text';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';

/** Thrown when the API refuses; carries the code the UI translates. */
export class CustomersRefused extends Error {
  constructor(
    readonly code: CustomersError | UnknownRefusal,
    /** Each field a save was refused on, when the API named them. */
    readonly refusals: readonly FieldRefusal[] = [],
  ) {
    super(codeText(code));
  }
}

const TAX_FAMILIES: readonly TaxFamily[] = ['vat', 'levy', 'stamp', 'withholding'];

/** The HTTP edge of the customers feature: the only code here that knows endpoints and generated types. */
@Injectable({ providedIn: 'root' })
export class CustomersApi {
  private readonly http = inject(HttpClient);
  private readonly injector = inject(Injector);

  /** What the customer form offers: the preset's registration numbers, its regimes and the company's active taxes. */
  async options(companyId: string): Promise<CustomerOptions> {
    return this.guard(async () =>
      toOptions(
        await firstValueFrom(
          this.http.get<CustomerOptionsCustomerOptionsRead>(path(companyId, 'customer-options')),
        ),
      ),
    );
  }

  /**
   * Where the customers the search finds are downloaded as a file: the same words, choices and order as the list, over
   * every page of them. A plain address, so the browser saves it with the session it already holds.
   */
  exportUrl(companyId: string, search: CustomerSearch, format: ExportFormat): string {
    return exportAddress(companyId, 'customers', toSearchParams(search), format);
  }

  /** One page of the customers the search finds, as Hydra carries it: the rows and the total. */
  async customers(companyId: string, search: CustomerSearch): Promise<ListPage<CustomerRow>> {
    return this.guard(async () => {
      const page = await firstValueFrom(
        this.http.get<ApiCompaniesCompanyIdcustomersGetCollectionResponse>(
          path(companyId, 'customers'),
          { headers: { Accept: 'application/ld+json' }, params: toSearchParams(search) },
        ),
      );
      if (page.totalItems === undefined)
        throw new Error('A page of customers came without its total.');
      return { rows: page.member.map(toCustomer), total: page.totalItems };
    });
  }

  async customer(companyId: string, id: string): Promise<CustomerRow> {
    return this.guard(async () =>
      toCustomer(
        await firstValueFrom(this.http.get<CustomerCustomerRead>(path(companyId, 'customers', id))),
      ),
    );
  }

  /** 409 when another customer of the company has the number; 422 naming the field the API refused. */
  async createCustomer(companyId: string, input: CustomerInput): Promise<CustomerRow> {
    return this.guard(async () =>
      toCustomer(
        await firstValueFrom(
          this.http.post<CustomerCustomerRead>(path(companyId, 'customers'), toCustomerBody(input)),
        ),
      ),
    );
  }

  /** `version` is the one the form was opened at: a later one saved elsewhere answers `record_changed`. */
  async reviseCustomer(
    companyId: string,
    id: string,
    input: CustomerInput,
    version: number | null,
  ): Promise<CustomerRow> {
    const body: CustomerCustomerRevise = { ...toCustomerBody(input), version };
    return this.guard(async () =>
      toCustomer(
        await firstValueFrom(
          this.http.put<CustomerCustomerRead>(path(companyId, 'customers', id), body),
        ),
      ),
    );
  }

  /**
   * The customer's account over a period; with no period, from the start of the company's year to its today. 404 for a
   * customer the company does not have, or one the account may not see the money of.
   */
  async statement(
    companyId: string,
    customerId: string,
    period: { from?: string; to?: string } = {},
  ): Promise<CustomerStatement> {
    let params = new HttpParams();
    if (period.from) params = params.set('from', period.from);
    if (period.to) params = params.set('to', period.to);
    return this.guard(async () =>
      toStatement(
        await firstValueFrom(
          this.http.get<CustomerStatementCustomerStatementRead>(
            `${path(companyId, 'customers', customerId)}/statement`,
            { params },
          ),
        ),
      ),
    );
  }

  /** The customer's running account as it stands today: due, late, on account and the limit. */
  async account(companyId: string, customerId: string): Promise<CustomerAccount> {
    return this.guard(async () =>
      toAccount(
        await firstValueFrom(
          this.http.get<CustomerAccountCustomerAccountRead>(
            `${path(companyId, 'customers', customerId)}/account`,
          ),
        ),
      ),
    );
  }

  /** Where the statement's PDF is, over the period asked for: a plain link, the browser shows the file. */
  statementPdfUrl(
    companyId: string,
    customerId: string,
    period: { from?: string; to?: string } = {},
  ): string {
    let params = new HttpParams();
    if (period.from) params = params.set('from', period.from);
    if (period.to) params = params.set('to', period.to);
    const query = params.toString();
    return `${path(companyId, 'customers', customerId)}/statement/pdf${query ? `?${query}` : ''}`;
  }

  async groups(companyId: string): Promise<CustomerGroupRow[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<CustomerGroupCustomerGroupRead[]>(path(companyId, 'customer-groups')),
        )
      ).map(toGroup),
    );
  }

  async createGroup(companyId: string, input: CustomerGroupInput): Promise<CustomerGroupRow> {
    const body: CustomerGroupCustomerGroupWrite = { ...input };
    return this.guard(
      async () =>
        toGroup(
          await firstValueFrom(
            this.http.post<CustomerGroupCustomerGroupRead>(
              path(companyId, 'customer-groups'),
              body,
            ),
          ),
        ),
      // A name already taken is refused on its field, said there as any refused value is.
      'invalid',
    );
  }

  /** `version` is the one the form was opened at: a later one saved elsewhere answers `record_changed`. */
  async reviseGroup(
    companyId: string,
    id: string,
    input: CustomerGroupInput,
    version: number | null,
  ): Promise<CustomerGroupRow> {
    const body: CustomerGroupRevise = { ...input, version };
    return this.guard(
      async () =>
        toGroup(
          await firstValueFrom(
            this.http.put<CustomerGroupCustomerGroupRead>(
              path(companyId, 'customer-groups', id),
              body,
            ),
          ),
        ),
      // A name already taken is refused on its field, said there as any refused value is.
      'invalid',
    );
  }

  /** A customer's contacts, the primary one first. */
  async contacts(companyId: string, customerId: string): Promise<ContactRow[]> {
    return this.guard(async () =>
      (
        await firstValueFrom(
          this.http.get<ContactContactRead[]>(contactsPath(companyId, customerId)),
        )
      ).map(toContact),
    );
  }

  async addContact(
    companyId: string,
    customerId: string,
    input: ContactInput,
  ): Promise<ContactRow> {
    const body: ContactContactWrite = { ...input };
    return this.guard(async () =>
      toContact(
        await firstValueFrom(
          this.http.post<ContactContactRead>(contactsPath(companyId, customerId), body),
        ),
      ),
    );
  }

  async reviseContact(
    companyId: string,
    customerId: string,
    id: string,
    input: ContactInput,
    version: number | null,
  ): Promise<ContactRow> {
    const body: ContactContactRevise = { ...input, version };
    return this.guard(
      async () =>
        toContact(
          await firstValueFrom(
            this.http.put<ContactContactRead>(
              `${contactsPath(companyId, customerId)}/${encodeURIComponent(id)}`,
              body,
            ),
          ),
        ),
      'number_taken',
      'contact_gone',
    );
  }

  /**
   * A 409 means what the endpoint makes it mean: a number or name another row has, or a group still in use. So does a
   * 404: the contact the path ends with, rather than the customer it stands under.
   */
  private async guard<T>(
    call: () => Promise<T>,
    conflict: CustomersError = 'number_taken',
    missing: CustomersError = 'not_found',
  ): Promise<T> {
    try {
      return await call();
    } catch (error) {
      throw refusedFor(
        error,
        new CustomersRefused(
          codeOf(error, conflict, missing),
          await formRefusalsIn(this.injector, error),
        ),
      );
    }
  }
}

function codeOf(
  error: unknown,
  conflict: CustomersError,
  missing: CustomersError,
): CustomersError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return failureOf(error);
  }
  switch (error.status) {
    case 404:
      return missing;
    case 409:
      return isRecordChanged(error.error) ? 'record_changed' : conflict;
    default:
      return unnamedRefusal(error);
  }
}

const path = (companyId: string, collection: string, id?: string): string =>
  `/api/companies/${encodeURIComponent(companyId)}/${collection}${id === undefined ? '' : `/${encodeURIComponent(id)}`}`;

const contactsPath = (companyId: string, customerId: string): string =>
  `${path(companyId, 'customers', customerId)}/contacts`;

function toSearchParams(search: CustomerSearch): HttpParams {
  let params = new HttpParams().set('page', search.page).set('itemsPerPage', search.itemsPerPage);
  if (typedText(search.q) !== '') params = params.set('q', typedText(search.q));
  for (const kind of search.kinds) params = params.append('kind[]', kind);
  for (const id of search.groupIds) params = params.append('customerGroupId[]', id);
  for (const code of search.regimes) params = params.append('taxRegime[]', code);
  if (search.isActive !== null) params = params.set('isActive', search.isActive);
  if (search.toCheck !== null) params = params.set('toCheck', search.toCheck);
  for (const [key, value] of Object.entries(search.intervals)) {
    params = params.set(apiRangeKey(key), value);
  }
  if (search.order !== null)
    params = params.set(`order[${search.order.key}]`, search.order.direction);
  return params;
}

function toCustomer(raw: CustomerCustomerRead | CustomerJsonldCustomerRead): CustomerRow {
  const shipping: CustomerAddress = {
    line1: raw.shippingAddressLine1 ?? null,
    line2: raw.shippingAddressLine2 ?? null,
    postalCode: raw.shippingPostalCode ?? null,
    city: raw.shippingCity ?? null,
    countryCode: raw.shippingCountryCode ?? null,
  };
  return {
    id: raw.id ?? '',
    // Every read carries it; a 0 would be refused by the API rather than taken for a version.
    version: raw.version ?? 0,
    number: raw.number ?? '',
    kind: CUSTOMER_KINDS.find((kind) => kind === raw.kind) ?? 'company',
    customerGroupId: raw.customerGroupId ?? null,
    taxRegime: raw.taxRegime ?? '',
    name: raw.name ?? '',
    legalName: raw.legalName ?? null,
    identifiers: raw.identifiers ?? {},
    email: raw.email ?? null,
    phone: raw.phone ?? null,
    website: raw.website ?? null,
    billingAddress: {
      line1: raw.billingAddressLine1 ?? null,
      line2: raw.billingAddressLine2 ?? null,
      postalCode: raw.billingPostalCode ?? null,
      city: raw.billingCity ?? null,
      countryCode: raw.billingCountryCode ?? null,
    },
    shippingAddress: Object.values(shipping).every((part) => part === null) ? null : shipping,
    defaultTaxComponentIds: (raw.defaultTaxComponentIds ?? []).filter(
      (id): id is string => typeof id === 'string',
    ),
    defaultDiscountRate: raw.defaultDiscountRate ?? null,
    notes: raw.notes ?? null,
    isActive: raw.isActive ?? true,
    customFields: { ...(raw.customFields ?? {}) },
    mergedInto: raw.mergedInto ?? null,
    toCheck: raw.toCheck ?? false,
    checkNote: raw.checkNote ?? null,
    // A reason this screen does not know is left out rather than shown raw.
    checkReasons: CUSTOMER_CHECK_REASONS.filter((reason) =>
      (raw.checkReasons ?? []).includes(reason),
    ),
    missingIdentifiers: [...(raw.missingIdentifiers ?? [])],
  };
}

function toCustomerBody(input: CustomerInput): CustomerCustomerWrite {
  const { billingAddress, shippingAddress, ...rest } = input;
  return {
    ...rest,
    identifiers: { ...input.identifiers },
    customFields: { ...input.customFields },
    billingAddressLine1: billingAddress.line1,
    billingAddressLine2: billingAddress.line2,
    billingPostalCode: billingAddress.postalCode,
    billingCity: billingAddress.city,
    billingCountryCode: billingAddress.countryCode,
    shippingAddressLine1: shippingAddress?.line1 ?? null,
    shippingAddressLine2: shippingAddress?.line2 ?? null,
    shippingPostalCode: shippingAddress?.postalCode ?? null,
    shippingCity: shippingAddress?.city ?? null,
    shippingCountryCode: shippingAddress?.countryCode ?? null,
  };
}

/** A tax of a family the screens know; another is left out. */
function toTax(tax: NonNullable<CustomerOptionsCustomerOptionsRead['taxes']>[number]): TaxOption[] {
  const family = TAX_FAMILIES.find((known) => known === tax.family);
  return family === undefined ? [] : [{ id: tax.id, code: tax.code, name: tax.name, family }];
}

function toOptions(raw: CustomerOptionsCustomerOptionsRead): CustomerOptions {
  return {
    countryCode: raw.countryCode ?? '',
    identifiers: (raw.identifiers ?? []).map((identifier) => ({
      key: identifier.key,
      label: identifier.label,
      pattern: identifier.pattern ?? null,
      requiredForBusiness: identifier.requiredForBusiness,
      ...(identifier.hint ? { hint: identifier.hint } : {}),
    })),
    regimes: (raw.regimes ?? []).map((regime) => ({
      code: regime.code,
      label: regime.label,
      excludedFamilies: regime.excludedFamilies.flatMap((family) =>
        TAX_FAMILIES.filter((known) => known === family),
      ),
    })),
    taxes: (raw.taxes ?? []).flatMap(toTax),
    retiredTaxes: (raw.retiredTaxes ?? []).flatMap(toTax),
  };
}

function toGroup(raw: CustomerGroupCustomerGroupRead): CustomerGroupRow {
  return {
    id: raw.id ?? '',
    name: raw.name ?? '',
    description: raw.description ?? null,
    customerCount: raw.customerCount ?? 0,
    // Every read carries it; a 0 would be refused by the API rather than taken for a version.
    version: raw.version ?? 0,
  };
}

const STATEMENT_KINDS: readonly StatementKind[] = [
  'invoice',
  'credit_note',
  'payment',
  'credit_transfer',
];

function toStatement(raw: CustomerStatementCustomerStatementRead): CustomerStatement {
  return {
    customerId: raw.customerId ?? '',
    customerName: raw.customerName ?? '',
    customerNumber: raw.customerNumber ?? '',
    currency: raw.currency ?? '',
    currencyScale: raw.currencyScale ?? 2,
    from: raw.from ?? '',
    to: raw.to ?? '',
    openingBalance: raw.openingBalance ?? '0',
    totalDebit: raw.totalDebit ?? '0',
    totalCredit: raw.totalCredit ?? '0',
    closingBalance: raw.closingBalance ?? '0',
    creditLimit: raw.creditLimit ?? '0',
    overCreditLimit: raw.overCreditLimit ?? false,
    creditBalance: raw.creditBalance ?? '0',
    lines: (raw.lines ?? []).map((line) => ({
      ...line,
      kind: STATEMENT_KINDS.find((kind) => kind === line.kind) ?? 'invoice',
    })),
  };
}

function toAccount(raw: CustomerAccountCustomerAccountRead): CustomerAccount {
  return {
    currency: raw.currency ?? '',
    currencyScale: raw.currencyScale ?? 2,
    day: raw.day ?? '',
    balance: raw.balance ?? '0',
    overdue: raw.overdue ?? '0',
    overdueCount: raw.overdueCount ?? 0,
    oldestOverdueDays: raw.oldestOverdueDays ?? null,
    onAccount: raw.onAccount ?? '0',
    owed: raw.owed ?? '0',
    creditLimit: raw.creditLimit ?? '0',
    overCreditLimit: raw.overCreditLimit ?? false,
  };
}

function toContact(raw: ContactContactRead): ContactRow {
  return {
    id: raw.id ?? '',
    firstName: raw.firstName ?? null,
    lastName: raw.lastName ?? null,
    email: raw.email ?? null,
    phone: raw.phone ?? null,
    role: raw.role ?? null,
    isPrimary: raw.isPrimary ?? false,
    // Every read carries it; a 0 would be refused by the API rather than taken for a version.
    version: raw.version ?? 0,
  };
}
